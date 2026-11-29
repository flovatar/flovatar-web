<?php

namespace App\Filament\Resources\Campaigns;

use App\Filament\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Resources\Campaigns\Pages\EditCampaign;
use App\Filament\Resources\Campaigns\Pages\ListCampaigns;
use App\Filament\Resources\Campaigns\Pages\ViewCampaign;
use App\Models\Crm\Campaign;
use App\Services\Crm\CampaignRunner;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Email campaigns: content, audience, pacing; sending is controlled from the campaign page (test, schedule, pause…). */
class CampaignResource extends Resource
{
    protected static ?string $model = Campaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|UnitEnum|null $navigationGroup = 'Email';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            Campaign::SENDING => 'info',
            Campaign::SCHEDULED => 'warning',
            Campaign::SENT => 'success',
            Campaign::PAUSED, Campaign::CANCELLED => 'danger',
            default => 'gray',
        };
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Campaign && $record->isEditable() && ! $record->started_at;
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof Campaign && in_array($record->status, [Campaign::DRAFT, Campaign::CANCELLED], true) && ! $record->started_at;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Content')->columnSpanFull()->schema([
                TextInput::make('name')->required()->maxLength(160)->helperText('Internal name (not shown to recipients).'),
                TextInput::make('subject')->required()->maxLength(250),
                TextInput::make('preheader')->maxLength(250)->helperText('Inbox preview text; injected hidden at the top of the HTML unless the HTML already contains it.'),
                CodeEditor::make('html')->label('HTML')->language(Language::Html)->required()
                    ->helperText('Full HTML document. Placeholders: {{unsubscribe_link}}, {{first_name}}, {{last_name}}, {{name}}, {{email}}, with fallbacks like {{first_name|friend}}. Without {{unsubscribe_link}} a footer with the link is added.'),
                Textarea::make('text')->label('Plain text')->rows(10)
                    ->helperText('Optional (the provider derives one from the HTML when empty). Same placeholders.'),
            ]),
            Section::make('Sender')->columns(3)->columnSpanFull()->schema([
                TextInput::make('from_name')->maxLength(120)->placeholder(fn () => (string) config('crm.from_name')),
                TextInput::make('from_address')->email()->maxLength(190)->placeholder(fn () => (string) config('crm.from_address'))
                    ->helperText('Must be on a domain verified in Resend.'),
                TextInput::make('reply_to')->email()->maxLength(190)->placeholder(fn () => (string) config('crm.reply_to')),
            ]),
            Section::make('Audience and pacing')->columns(3)->columnSpanFull()->schema([
                Select::make('list_id')->label('Audience')->relationship('list', 'name')->preload()->searchable()
                    ->placeholder('All subscribed contacts')
                    ->helperText('Only subscribed contacts of the list/segment are mailed.'),
                TextInput::make('rate_per_hour')->label('Emails per hour')->numeric()->minValue(1)->maxValue(100000)
                    ->placeholder(fn () => (string) config('crm.rate_per_hour'))
                    ->helperText('600/h sends 6,000 emails in about 10 hours (gentle on a domain that has not sent bulk mail for a while).'),
                Toggle::make('breaker_enabled')->label('Safety breaker')->default(true)->inline(false)
                    ->helperText(fn () => sprintf('Pauses automatically above %s%% bounces or %s%% complaints (after %d emails).',
                        config('crm.breaker.bounce_rate') * 100, config('crm.breaker.complaint_rate') * 100, config('crm.breaker.min_sends'))),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $stat = fn (string $key) => fn (Campaign $record) => $record->stats()[$key];
        $rate = fn (string $key) => function (Campaign $record) use ($key) {
            $s = $record->stats();

            return $s['accepted'] ? round($s[$key] * 100 / $s['accepted'], 2).'%' : '–';
        };

        return $schema->components([
            Section::make('Not ready to send')->columnSpanFull()
                ->visible(fn (Campaign $record) => $record->isEditable() && app(CampaignRunner::class)->problems($record) !== [])
                ->schema([
                    TextEntry::make('problems')->hiddenLabel()->color('danger')->listWithLineBreaks()->bulleted()
                        ->state(fn (Campaign $record) => app(CampaignRunner::class)->problems($record)),
                ]),
            Section::make('Status')->columns(4)->columnSpanFull()->schema([
                TextEntry::make('status')->badge()->color(fn (?string $state) => self::statusColor($state)),
                TextEntry::make('audience')->state(fn (Campaign $record) => $record->list?->name ?? 'All subscribed contacts'),
                TextEntry::make('audience_now')->label('Subscribed in audience now')->state(fn (Campaign $record) => $record->audienceQuery()->count()),
                TextEntry::make('pacing')->state(fn (Campaign $record) => $record->ratePerHour().' / hour'),
                TextEntry::make('scheduled_at')->dateTime('Y-m-d H:i T')->placeholder('–'),
                TextEntry::make('started_at')->dateTime('Y-m-d H:i T')->placeholder('–'),
                TextEntry::make('finished_at')->dateTime('Y-m-d H:i T')->placeholder('–'),
                TextEntry::make('paused_reason')->placeholder('–')->color('danger'),
            ]),
            Section::make('Delivery')->columns(6)->columnSpanFull()->schema([
                TextEntry::make('s_recipients')->label('Recipients')->state($stat('recipients')),
                TextEntry::make('s_pending')->label('Waiting')->state(fn (Campaign $r) => $r->stats()['pending'] + $r->stats()['queued']),
                TextEntry::make('s_accepted')->label('Sent')->state($stat('accepted')),
                TextEntry::make('s_delivered')->label('Delivered')->state($stat('delivered')),
                TextEntry::make('s_opened')->label('Opened')->state($stat('opened')),
                TextEntry::make('s_clicked')->label('Clicked')->state($stat('clicked')),
                TextEntry::make('s_bounced')->label('Bounced')->state($stat('bounced')),
                TextEntry::make('s_bounce_rate')->label('Bounce rate')->state($rate('bounced')),
                TextEntry::make('s_complained')->label('Complaints')->state($stat('complained')),
                TextEntry::make('s_complaint_rate')->label('Complaint rate')->state($rate('complained')),
                TextEntry::make('s_failed')->label('Failed')->state($stat('failed')),
                TextEntry::make('s_skipped')->label('Skipped')->state(fn (Campaign $r) => $r->stats()['skipped'] + $r->stats()['suppressed'] + $r->stats()['cancelled']),
            ]),
            Section::make('Message')->columnSpanFull()->schema([
                Grid::make(3)->schema([
                    TextEntry::make('subject'),
                    TextEntry::make('preheader')->placeholder('–'),
                    TextEntry::make('from')->state(fn (Campaign $record) => $record->fromHeader()),
                ]),
                ViewEntry::make('preview')->hiddenLabel()->view('filament.crm.campaign-preview'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $rate = fn (string $key) => function (Campaign $record) use ($key) {
            $s = $record->stats();

            return $s['accepted'] ? round($s[$key] * 100 / $s['accepted'], 2).'%' : '–';
        };

        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('status')->badge()->color(fn (?string $state) => self::statusColor($state))->sortable(),
                TextColumn::make('list.name')->label('Audience')->placeholder('All subscribed'),
                TextColumn::make('scheduled_at')->dateTime('Y-m-d H:i')->sortable()->placeholder('–'),
                TextColumn::make('recipients_count')->label('Recipients'),
                TextColumn::make('accepted')->label('Sent')->state(fn (Campaign $record) => $record->stats()['accepted']),
                TextColumn::make('delivered')->state(fn (Campaign $record) => $record->stats()['delivered']),
                TextColumn::make('bounce_rate')->label('Bounces')->state($rate('bounced')),
                TextColumn::make('complaint_rate')->label('Complaints')->state($rate('complained')),
                TextColumn::make('opened')->state(fn (Campaign $record) => $record->stats()['opened'])->toggleable(),
                TextColumn::make('clicked')->state(fn (Campaign $record) => $record->stats()['clicked'])->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(array_combine(Campaign::STATUSES, array_map('ucfirst', Campaign::STATUSES))),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCampaigns::route('/'),
            'create' => CreateCampaign::route('/create'),
            'view' => ViewCampaign::route('/{record}'),
            'edit' => EditCampaign::route('/{record}/edit'),
        ];
    }
}

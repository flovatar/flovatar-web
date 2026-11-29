<?php

namespace App\Filament\Resources\ContactLists;

use App\Filament\Resources\ContactLists\Pages\CreateContactList;
use App\Filament\Resources\ContactLists\Pages\EditContactList;
use App\Filament\Resources\ContactLists\Pages\ListContactLists;
use App\Models\Crm\Contact;
use App\Models\Crm\ContactList;
use App\Models\Crm\Tag;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Audiences: static lists (members added from the Contacts table) and segments (rules over all contacts).
 * Campaigns send only to the SUBSCRIBED members.
 */
class ContactListResource extends Resource
{
    protected static ?string $model = ContactList::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'Email';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Lists & segments';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        $tags = fn () => Tag::orderBy('name')->pluck('name', 'id')->all();

        return $schema->components([
            Section::make()->columns(2)->columnSpanFull()->schema([
                TextInput::make('name')->required()->maxLength(160),
                Select::make('type')->required()->default(ContactList::SEGMENT)->live()
                    ->options([ContactList::SEGMENT => 'Segment (rules)', ContactList::STATIC => 'Static list (members)'])
                    ->helperText('Static members are added from Contacts → select → "Add to static list".'),
                Textarea::make('description')->columnSpanFull()->rows(2),
            ]),
            Section::make('Segment rules')->description('All rules must match. Only subscribed contacts are ever mailed.')
                ->visible(fn (Get $get) => $get('type') === ContactList::SEGMENT)
                ->columns(2)->columnSpanFull()->schema([
                    Select::make('filters.tags_any')->label('Has any of these tags')->multiple()->options($tags),
                    Select::make('filters.tags_none')->label('Has none of these tags')->multiple()->options($tags),
                    Select::make('filters.sources')->label('Source is one of')->multiple()
                        ->options(fn () => Contact::query()->whereNotNull('source')->distinct()->orderBy('source')->pluck('source', 'source')->all()),
                    DatePicker::make('filters.created_after')->label('Added on or after'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('type')->badge()->color(fn (string $state) => $state === ContactList::SEGMENT ? 'info' : 'gray'),
                TextColumn::make('subscribed')->label('Subscribed members')->state(fn (ContactList $record) => $record->subscribedCount()),
                TextColumn::make('all')->label('All members')->state(fn (ContactList $record) => $record->memberQuery()->count())->toggleable(),
                TextColumn::make('updated_at')->dateTime('Y-m-d H:i')->sortable()->toggleable(),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContactLists::route('/'),
            'create' => CreateContactList::route('/create'),
            'edit' => EditContactList::route('/{record}/edit'),
        ];
    }
}

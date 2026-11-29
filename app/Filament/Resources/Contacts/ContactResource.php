<?php

namespace App\Filament\Resources\Contacts;

use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\Crm\Contact;
use App\Models\Crm\ContactList;
use App\Models\Crm\Tag;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

/** CRM contacts. Status is the only thing that decides who can be mailed: only "subscribed". */
class ContactResource extends Resource
{
    protected static ?string $model = Contact::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Email';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'email';

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'subscribed' => 'success',
            'pending' => 'warning',
            'bounced', 'complained' => 'danger',
            default => 'gray',
        };
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return array_combine(Contact::STATUSES, array_map('ucfirst', Contact::STATUSES));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Contact')->columns(2)->columnSpanFull()->schema([
                TextInput::make('email')->email()->required()->maxLength(254)
                    ->unique(ignoreRecord: true)
                    ->dehydrateStateUsing(fn (?string $state) => Contact::normalizeEmail($state)),
                Select::make('status')->required()->default('pending')->options(self::statusOptions())
                    ->helperText('Only "subscribed" contacts are ever mailed. Set it only with real consent.'),
                TextInput::make('first_name')->maxLength(120),
                TextInput::make('last_name')->maxLength(120),
                TextInput::make('source')->maxLength(64)->default('admin'),
                DateTimePicker::make('consent_at')->label('Consent at')->seconds(false),
                Select::make('tags')->relationship('tags', 'name')->multiple()->preload()
                    ->createOptionForm([TextInput::make('name')->required()->maxLength(120)->unique('crm_tags', 'name')]),
                Select::make('lists')->label('Static lists')
                    ->relationship('lists', 'name', fn ($query) => $query->where('type', ContactList::STATIC))
                    ->multiple()->preload(),
            ]),
            Section::make('Activity')->columns(3)->columnSpanFull()->collapsed()->visibleOn('edit')->schema([
                TextInput::make('last_event')->disabled()->dehydrated(false),
                DateTimePicker::make('last_event_at')->disabled()->dehydrated(false),
                DateTimePicker::make('unsubscribed_at')->disabled()->dehydrated(false),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('email')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('email')->searchable()->copyable(),
                TextColumn::make('first_name')->label('Name')->formatStateUsing(fn ($state, Contact $record) => $record->displayName())
                    ->searchable(['first_name', 'last_name'])->toggleable(),
                TextColumn::make('status')->badge()->color(fn (?string $state) => self::statusColor($state))->sortable(),
                TextColumn::make('source')->sortable()->toggleable(),
                TextColumn::make('tags.name')->label('Tags')->badge()->color('gray')->toggleable(),
                TextColumn::make('last_event')->toggleable(),
                TextColumn::make('created_at')->dateTime('Y-m-d H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::statusOptions())->multiple(),
                SelectFilter::make('source')->options(fn () => Contact::query()->whereNotNull('source')->distinct()->orderBy('source')->pluck('source', 'source')->all()),
                SelectFilter::make('tags')->relationship('tags', 'name')->multiple()->preload(),
                SelectFilter::make('lists')->relationship('lists', 'name')->multiple()->preload(),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('tag')->label('Add tag')->icon(Heroicon::OutlinedTag)
                        ->schema([Select::make('tag')->options(fn () => Tag::orderBy('name')->pluck('name', 'id'))->required()])
                        ->action(function (Collection $records, array $data) {
                            Tag::findOrFail($data['tag'])->contacts()->syncWithoutDetaching($records->pluck('id'));
                            Notification::make()->title('Tag added to '.$records->count().' contacts')->success()->send();
                        })->deselectRecordsAfterCompletion(),
                    BulkAction::make('list')->label('Add to static list')->icon(Heroicon::OutlinedQueueList)
                        ->schema([Select::make('list')->options(fn () => ContactList::where('type', ContactList::STATIC)->orderBy('name')->pluck('name', 'id'))->required()])
                        ->action(function (Collection $records, array $data) {
                            ContactList::findOrFail($data['list'])->contacts()->syncWithoutDetaching($records->pluck('id'));
                            Notification::make()->title('Added '.$records->count().' contacts to the list')->success()->send();
                        })->deselectRecordsAfterCompletion(),
                    BulkAction::make('unsubscribe')->label('Unsubscribe')->icon(Heroicon::OutlinedNoSymbol)->color('warning')
                        ->requiresConfirmation()
                        ->action(function (Collection $records) {
                            $records->each(fn (Contact $c) => $c->suppress(Contact::UNSUBSCRIBED, 'unsubscribed_by_admin'));
                            Notification::make()->title($records->count().' contacts unsubscribed')->success()->send();
                        })->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()
                        ->modalDescription('Deleting forgets the address entirely (also its unsubscribe/bounce status, so a later import could add it again). Prefer "Unsubscribe" unless this is an erasure request.'),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContacts::route('/'),
            'create' => CreateContact::route('/create'),
            'edit' => EditContact::route('/{record}/edit'),
        ];
    }
}

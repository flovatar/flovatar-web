<?php

namespace App\Filament\Widgets;

use App\Models\Crm\Contact;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Dashboard: contacts by status (only "subscribed" is mailable). */
class CrmContactsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    protected ?string $heading = 'Contacts';

    protected function getStats(): array
    {
        $by = Contact::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $n = fn (string $s) => number_format((int) ($by[$s] ?? 0));

        return [
            Stat::make('Subscribed', $n(Contact::SUBSCRIBED))->description('mailable')->color('success'),
            Stat::make('Pending', $n(Contact::PENDING))->description('awaiting confirmation'),
            Stat::make('Unsubscribed', $n(Contact::UNSUBSCRIBED)),
            Stat::make('Bounced', $n(Contact::BOUNCED))->color('danger'),
            Stat::make('Complained', $n(Contact::COMPLAINED))->color('danger'),
        ];
    }
}

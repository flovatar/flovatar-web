<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Campaigns\CampaignResource;
use App\Models\Crm\Campaign;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Dashboard: latest campaigns with delivery, bounce and complaint rates. */
class CrmRecentCampaigns extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $rate = fn (string $key) => function (Campaign $record) use ($key) {
            $s = $record->stats();

            return $s['accepted'] ? round($s[$key] * 100 / $s['accepted'], 2).'%' : '–';
        };

        return $table
            ->heading('Recent campaigns')
            ->query(Campaign::query()->latest('id')->limit(5))
            ->paginated(false)
            ->recordUrl(fn (Campaign $record) => CampaignResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('status')->badge()->color(fn (?string $state) => CampaignResource::statusColor($state)),
                TextColumn::make('scheduled_at')->dateTime('Y-m-d H:i')->placeholder('–'),
                TextColumn::make('accepted')->label('Sent')->state(fn (Campaign $record) => $record->stats()['accepted'].' / '.$record->recipients_count),
                TextColumn::make('delivered_rate')->label('Delivered')->state($rate('delivered')),
                TextColumn::make('bounce_rate')->label('Bounces')->state($rate('bounced')),
                TextColumn::make('complaint_rate')->label('Complaints')->state($rate('complained')),
                TextColumn::make('open_rate')->label('Opens')->state($rate('opened')),
            ]);
    }
}

<?php

namespace App\Filament\Resources\Campaigns\Pages;

use App\Filament\Resources\Campaigns\CampaignResource;
use App\Models\Crm\Campaign;
use App\Services\Crm\CampaignRunner;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Throwable;

/** Campaign page: stats + preview, and every sending control (test, send now, schedule, pause, resume, cancel). */
class ViewCampaign extends ViewRecord
{
    protected static string $resource = CampaignResource::class;

    private function campaign(): Campaign
    {
        /** @var Campaign $c */
        $c = $this->getRecord();

        return $c;
    }

    private function run(callable $fn, string $ok): void
    {
        try {
            $fn(app(CampaignRunner::class), $this->campaign());
            Notification::make()->title($ok)->success()->send();
        } catch (Throwable $e) {
            Notification::make()->title('Not done')->body($e->getMessage())->danger()->persistent()->send();
        }
        $this->record->refresh();
    }

    private function estimate(Campaign $c): string
    {
        $n = $c->audienceQuery()->count();
        $hours = $n / max(1, $c->ratePerHour());

        return sprintf('%s subscribed recipients at %d/hour: about %s.', number_format($n), $c->ratePerHour(),
            $hours < 1 ? trans_choice(':count minute|:count minutes', max(1, (int) round($hours * 60))) : round($hours, 1).' hours');
    }

    protected function getHeaderActions(): array
    {
        $c = fn () => $this->campaign();

        return [
            Action::make('testSend')->label('Send test')->icon(Heroicon::OutlinedBeaker)->color('gray')
                ->schema([TextInput::make('email')->label('Send a test to')->email()->required()
                    ->helperText('Subject gets a [TEST] prefix, placeholders use sample values, the unsubscribe link is inert.')])
                ->action(fn (array $data) => $this->run(fn (CampaignRunner $r, Campaign $x) => $r->testSend($x, $data['email']), 'Test email sent to '.$data['email'])),

            Action::make('sendNow')->label('Send now')->icon(Heroicon::OutlinedPaperAirplane)->color('primary')
                ->visible(fn () => in_array($c()->status, [Campaign::DRAFT, Campaign::SCHEDULED], true))
                ->requiresConfirmation()
                ->modalHeading('Start sending now?')
                ->modalDescription(fn () => $this->estimate($c()).' Pausing is possible at any time.')
                ->action(fn () => $this->run(fn (CampaignRunner $r, Campaign $x) => $r->start($x), 'Sending started')),

            Action::make('schedule')->label(fn () => $c()->status === Campaign::SCHEDULED ? 'Reschedule' : 'Schedule')
                ->icon(Heroicon::OutlinedClock)->color('warning')
                ->visible(fn () => in_array($c()->status, [Campaign::DRAFT, Campaign::SCHEDULED], true))
                ->schema([DateTimePicker::make('scheduled_at')->label('Send at (UTC)')->timezone('UTC')->seconds(false)->required()
                    ->minDate(now()->subMinute())->default(fn () => $c()->scheduled_at)])
                ->modalDescription(fn () => $this->estimate($c()))
                ->action(fn (array $data) => $this->run(
                    fn (CampaignRunner $r, Campaign $x) => $r->schedule($x, Carbon::parse($data['scheduled_at'], 'UTC')),
                    'Scheduled for '.Carbon::parse($data['scheduled_at'], 'UTC')->format('Y-m-d H:i').' UTC')),

            Action::make('unschedule')->label('Unschedule')->icon(Heroicon::OutlinedXMark)->color('gray')
                ->visible(fn () => $c()->status === Campaign::SCHEDULED)
                ->action(fn () => $this->run(fn (CampaignRunner $r, Campaign $x) => $r->unschedule($x), 'Back to draft')),

            Action::make('pause')->label('Pause')->icon(Heroicon::OutlinedPause)->color('warning')
                ->visible(fn () => $c()->status === Campaign::SENDING)
                ->action(fn () => $this->run(fn (CampaignRunner $r, Campaign $x) => $r->pause($x, 'Paused by an admin.'), 'Paused')),

            Action::make('resume')->label('Resume')->icon(Heroicon::OutlinedPlay)->color('success')
                ->visible(fn () => $c()->status === Campaign::PAUSED)
                ->schema([Toggle::make('disable_breaker')->label('Turn the safety breaker off for this campaign')
                    ->helperText('Only if you checked the bounces/complaints and want to continue anyway.')])
                ->action(fn (array $data) => $this->run(fn (CampaignRunner $r, Campaign $x) => $r->resume($x, (bool) ($data['disable_breaker'] ?? false)), 'Resumed')),

            Action::make('cancel')->label('Cancel campaign')->icon(Heroicon::OutlinedStop)->color('danger')
                ->visible(fn () => in_array($c()->status, [Campaign::SCHEDULED, Campaign::SENDING, Campaign::PAUSED], true))
                ->requiresConfirmation()->modalDescription('Emails not sent yet are dropped. This cannot be undone.')
                ->action(fn () => $this->run(fn (CampaignRunner $r, Campaign $x) => $r->cancel($x), 'Cancelled')),

            EditAction::make(),
        ];
    }
}

<?php

namespace Tests\Feature;

use App\Models\Crm\Campaign;
use App\Models\Crm\CampaignSend;
use App\Models\Crm\Contact;
use App\Services\Crm\CampaignRunner;
use Illuminate\Support\Facades\Http;
use Tests\CrmTestCase;

/** Safety breaker: auto-pause when bounce rate > 4 % or complaint rate > 0.1 % after the first N accepted emails. */
class CrmBreakerTest extends CrmTestCase
{
    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        config(['crm.breaker.min_sends' => 20]);
        Http::fake(['api.resend.com/emails/batch' => fn ($r) => Http::response(['data' => array_map(fn () => ['id' => 'em_'.uniqid()], $r->data())])]);
        $this->campaign = Campaign::create(['name' => 'B', 'subject' => 'S', 'html' => '<a href="{{unsubscribe_link}}">u</a>', 'status' => 'sending', 'started_at' => now()]);
    }

    /** @param array<string,int> $counts status => n */
    private function sends(array $counts): void
    {
        $i = 0;
        foreach ($counts as $status => $n) {
            for ($k = 0; $k < $n; $k++) {
                $c = Contact::create(['email' => 'b'.(++$i).'@example.test', 'status' => 'subscribed']);
                CampaignSend::create(['campaign_id' => $this->campaign->id, 'contact_id' => $c->id, 'email' => $c->email, 'status' => $status, 'resend_id' => $status === 'pending' ? null : 'em_'.$i]);
            }
        }
    }

    public function test_bounce_rate_above_limit_pauses_after_min_sends(): void
    {
        $this->sends(['delivered' => 18, 'bounced' => 2, 'pending' => 10]); // 10 %
        app(CampaignRunner::class)->tick();
        $c = $this->campaign->fresh();
        $this->assertSame('paused', $c->status);
        $this->assertStringContainsString('bounce rate', $c->paused_reason);
        Http::assertNothingSent();
    }

    public function test_no_decision_before_min_sends(): void
    {
        $this->sends(['delivered' => 8, 'bounced' => 2, 'pending' => 10]); // 20 % but only 10 accepted
        app(CampaignRunner::class)->tick();
        $this->assertSame('sending', $this->campaign->fresh()->status);
    }

    public function test_complaint_rate_above_limit_pauses(): void
    {
        config(['crm.breaker.min_sends' => 100]);
        $this->sends(['delivered' => 199, 'complained' => 1, 'pending' => 5]); // 0.5 %
        app(CampaignRunner::class)->tick();
        $this->assertStringContainsString('complaint rate', (string) $this->campaign->fresh()->paused_reason);
    }

    public function test_rates_within_limits_keep_sending(): void
    {
        $this->sends(['delivered' => 99, 'bounced' => 1, 'pending' => 5]); // 1 %, no complaints
        app(CampaignRunner::class)->tick();
        $this->assertSame('sending', $this->campaign->fresh()->status);
    }

    public function test_disabled_breaker_and_resume_override(): void
    {
        $this->sends(['delivered' => 18, 'bounced' => 2, 'pending' => 10]);
        app(CampaignRunner::class)->tick();
        $this->assertSame('paused', $this->campaign->fresh()->status);
        app(CampaignRunner::class)->resume($this->campaign->fresh());
        app(CampaignRunner::class)->tick();
        $this->assertSame('paused', $this->campaign->fresh()->status, 'still above the limit: pauses again');
        app(CampaignRunner::class)->resume($this->campaign->fresh(), disableBreaker: true);
        app(CampaignRunner::class)->tick();
        $this->assertSame('sending', $this->campaign->fresh()->status);
        $this->assertFalse($this->campaign->fresh()->breaker_enabled);
    }
}

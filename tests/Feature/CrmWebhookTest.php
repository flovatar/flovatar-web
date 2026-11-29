<?php

namespace Tests\Feature;

use App\Models\Crm\Campaign;
use App\Models\Crm\CampaignSend;
use App\Models\Crm\Contact;
use App\Models\Crm\CrmEvent;
use App\Services\Crm\MessageBuilder;
use Tests\CrmTestCase;

/**
 * Resend webhooks (/api/crm/webhooks/resend): svix signature (RESEND_WEBHOOK_SECRET) verified on the raw body with a
 * 5-minute timestamp tolerance; events update the send and the contact (hard bounce / complaint / suppression →
 * contact suppressed); retries (same svix-id) are processed once; complaints/bounces can trip the safety breaker.
 */
class CrmWebhookTest extends CrmTestCase
{
    private Campaign $campaign;

    private Contact $contact;

    private CampaignSend $send;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campaign = Campaign::create(['name' => 'W', 'subject' => 'S', 'html' => 'x', 'status' => 'sending']);
        $this->contact = Contact::create(['email' => 'w@example.test', 'status' => 'subscribed']);
        $this->send = CampaignSend::create(['campaign_id' => $this->campaign->id, 'contact_id' => $this->contact->id, 'email' => 'w@example.test', 'status' => 'sent', 'resend_id' => 'em_123', 'sent_at' => now()]);
    }

    private function hook(string $type, array $data = [], ?string $id = null, ?int $ts = null, ?string $secret = null): \Illuminate\Testing\TestResponse
    {
        $body = json_encode(['type' => $type, 'created_at' => now()->toIso8601String(), 'data' => $data + [
            'email_id' => 'em_123', 'to' => ['w@example.test'], 'subject' => 'S',
            'tags' => ['crm_campaign' => (string) $this->campaign->id, 'crm_send' => (string) $this->send->id, 'crm_site' => MessageBuilder::siteTag()],
        ]]);
        $id ??= 'msg_'.bin2hex(random_bytes(6));
        $ts ??= time();
        $secret ??= (string) config('crm.resend.webhook_secret');
        $key = base64_decode(substr($secret, 6));
        $sig = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$ts}.{$body}", $key, true));

        return $this->call('POST', '/api/crm/webhooks/resend', [], [], [], [
            'HTTP_SVIX_ID' => $id, 'HTTP_SVIX_TIMESTAMP' => (string) $ts, 'HTTP_SVIX_SIGNATURE' => 'v1,bogus '.$sig,
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    public function test_rejects_bad_signature_wrong_secret_and_old_timestamp(): void
    {
        $this->call('POST', '/api/crm/webhooks/resend', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"type":"email.delivered"}')->assertStatus(401);
        $this->hook('email.delivered', secret: 'whsec_'.base64_encode('another-secret-another-secret-12'))->assertStatus(401);
        $this->hook('email.delivered', ts: time() - 600)->assertStatus(401);
        $this->assertNull($this->send->fresh()->delivered_at);
        $this->assertSame(0, CrmEvent::count());
    }

    public function test_unconfigured_secret_refuses_everything(): void
    {
        $this->hook('email.delivered')->assertOk();
        config(['crm.resend.webhook_secret' => null]);
        $this->call('POST', '/api/crm/webhooks/resend', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(401);
    }

    public function test_delivered_opened_clicked_and_delayed(): void
    {
        $this->hook('email.delivery_delayed')->assertOk();
        $this->assertNotNull($this->send->fresh()->delayed_at);
        $this->hook('email.delivered')->assertOk();
        $this->hook('email.opened')->assertOk();
        $this->hook('email.clicked', ['click' => ['link' => 'https://example.test/x']])->assertOk();
        $s = $this->send->fresh();
        $this->assertSame('delivered', $s->status);
        $this->assertNotNull($s->delivered_at);
        $this->assertNotNull($s->opened_at);
        $this->assertNotNull($s->clicked_at);
        $this->assertSame('subscribed', $this->contact->fresh()->status);
        $this->assertSame('clicked', $this->contact->fresh()->last_event);
    }

    public function test_hard_bounce_suppresses_the_contact(): void
    {
        $this->hook('email.bounced', ['bounce' => ['type' => 'Permanent', 'subType' => 'General', 'message' => 'no such user']])->assertOk();
        $this->assertSame('bounced', $this->send->fresh()->status);
        $this->assertNotNull($this->send->fresh()->bounced_at);
        $this->assertSame('bounced', $this->contact->fresh()->status);
    }

    public function test_transient_bounce_does_not_suppress(): void
    {
        $this->hook('email.bounced', ['bounce' => ['type' => 'Transient', 'subType' => 'MailboxFull']])->assertOk();
        $this->assertSame('subscribed', $this->contact->fresh()->status);
        $this->assertNotNull($this->send->fresh()->delayed_at);
    }

    public function test_complaint_suppresses_and_wins_over_later_delivered(): void
    {
        $this->hook('email.complained')->assertOk();
        $this->hook('email.delivered')->assertOk(); // out-of-order delivery event
        $this->assertSame('complained', $this->send->fresh()->status);
        $this->assertSame('complained', $this->contact->fresh()->status);
    }

    public function test_suppressed_and_failed(): void
    {
        $this->hook('email.suppressed', ['suppressed' => ['type' => 'OnAccountSuppressionList']])->assertOk();
        $this->assertSame('suppressed', $this->send->fresh()->status);
        $this->assertSame('bounced', $this->contact->fresh()->status);

        $other = CampaignSend::create(['campaign_id' => $this->campaign->id, 'contact_id' => Contact::create(['email' => 'f@example.test', 'status' => 'subscribed'])->id, 'email' => 'f@example.test', 'status' => 'sent', 'resend_id' => 'em_f']);
        $this->hook('email.failed', ['email_id' => 'em_f', 'to' => ['f@example.test'], 'tags' => [], 'failed' => ['reason' => 'x']])->assertOk();
        $this->assertSame('failed', $other->fresh()->status);
    }

    public function test_retries_with_the_same_svix_id_are_processed_once(): void
    {
        $this->hook('email.opened', id: 'msg_same')->assertOk();
        $this->hook('email.opened', id: 'msg_same')->assertOk();
        $this->assertSame(1, CrmEvent::where('provider_id', 'msg_same')->count());
    }

    public function test_events_of_other_sites_are_ignored_and_unknown_ids_are_harmless(): void
    {
        $this->hook('email.bounced', ['bounce' => ['type' => 'Permanent'], 'tags' => ['crm_site' => 'othersite000']])->assertOk();
        $this->assertSame('subscribed', $this->contact->fresh()->status);
        $this->hook('email.delivered', ['email_id' => 'em_unknown', 'to' => ['nobody@example.test'], 'tags' => []])->assertOk();
    }

    public function test_bounce_of_a_non_campaign_email_still_suppresses_a_known_contact(): void
    {
        $this->hook('email.bounced', ['email_id' => 'em_transactional', 'tags' => [], 'bounce' => ['type' => 'Permanent']])->assertOk();
        $this->assertSame('bounced', $this->contact->fresh()->status);
    }

    public function test_complaints_trip_the_breaker_immediately(): void
    {
        config(['crm.breaker.min_sends' => 1]);
        $this->hook('email.complained')->assertOk();
        $this->assertSame('paused', $this->campaign->fresh()->status);
    }

    public function test_falls_back_to_the_email_id_when_tags_are_missing(): void
    {
        $this->hook('email.delivered', ['tags' => []])->assertOk();
        $this->assertSame('delivered', $this->send->fresh()->status);
    }
}

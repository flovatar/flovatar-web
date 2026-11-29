<?php

namespace Tests\Feature;

use App\Jobs\Crm\SendCampaignBatch;
use App\Models\Crm\Campaign;
use App\Models\Crm\CampaignSend;
use App\Models\Crm\Contact;
use App\Models\Crm\ContactList;
use App\Models\Crm\Tag;
use App\Services\Crm\CampaignRunner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\CrmTestCase;

/**
 * Campaign sending through the Resend batch API (HTTP faked): audience = subscribed contacts only (deduped), batches of
 * at most 100 with an Idempotency-Key per batch, pacing by rate_per_hour from the scheduler tick, per-contact
 * personalisation + RFC 8058 headers, backoff on 429/5xx, pause/resume/cancel, schedule, test sends.
 */
class CrmSendingTest extends CrmTestCase
{
    private int $ids = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2030-01-15 12:00:00');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fakeResend(): void
    {
        Http::fake([
            'api.resend.com/emails/batch' => function (Request $r) {
                return Http::response(['data' => array_map(fn () => ['id' => 'em_'.(++$this->ids)], $r->data())]);
            },
            'api.resend.com/emails' => fn () => Http::response(['id' => 'em_'.(++$this->ids)]),
        ]);
    }

    private function contacts(int $n, string $status = 'subscribed', string $prefix = 'u'): array
    {
        return array_map(fn ($i) => Contact::create(['email' => "{$prefix}{$i}@example.test", 'first_name' => "N{$i}", 'status' => $status]), range(1, $n));
    }

    private function campaign(array $attrs = []): Campaign
    {
        return Campaign::create($attrs + [
            'name' => 'Test', 'subject' => 'Hello {{first_name|friend}}', 'preheader' => 'Pre',
            'html' => '<html><body><p>Hi {{ first_name }}</p><a href="{{unsubscribe_link}}">Unsubscribe</a></body></html>',
            'text' => "Hi {{first_name}}\nUnsubscribe: {{unsubscribe_link}}",
            'rate_per_hour' => 600,
        ]);
    }

    private function runner(): CampaignRunner
    {
        return app(CampaignRunner::class);
    }

    public function test_start_materialises_only_subscribed_audience_members_once(): void
    {
        $subs = $this->contacts(3);
        $this->contacts(1, 'unsubscribed', 'x');
        $this->contacts(1, 'bounced', 'y');
        $this->contacts(1, 'complained', 'z');
        $this->contacts(1, 'pending', 'p');
        $c = $this->campaign();
        $this->runner()->start($c);
        $c->refresh();
        $this->assertSame('sending', $c->status);
        $this->assertSame(3, $c->recipients_count);
        $this->assertEqualsCanonicalizing(array_map(fn ($x) => $x->id, $subs), CampaignSend::pluck('contact_id')->all());
        $this->runner()->start($c); // second start is a no-op (no duplicates)
        $this->assertSame(3, CampaignSend::count());
    }

    public function test_static_list_and_segment_audiences(): void
    {
        [$a, $b, $c] = $this->contacts(3);
        $sport = Tag::create(['name' => 'Sport']);
        $main = Tag::create(['name' => 'Main']);
        $a->tags()->attach($main);
        $b->tags()->attach([$main->id, $sport->id]);
        $c->tags()->attach($sport);
        $list = ContactList::create(['name' => 'Static', 'type' => 'static']);
        $list->contacts()->attach([$a->id, $c->id]);
        $this->assertSame(2, $this->campaign(['list_id' => $list->id])->audienceQuery()->count());
        $seg = ContactList::create(['name' => 'Main not sport', 'type' => 'segment', 'filters' => ['tags_any' => [$main->id], 'tags_none' => [$sport->id]]]);
        $this->assertSame([$a->id], $this->campaign(['list_id' => $seg->id])->audienceQuery()->pluck('id')->all());
    }

    public function test_tick_sends_a_paced_batch_with_idempotency_key_headers_and_personalisation(): void
    {
        $this->fakeResend();
        $this->contacts(25);
        $c = $this->campaign();
        $this->runner()->start($c);

        $this->runner()->tick();
        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) use ($c) {
            $first = $r->data()[0];

            return $r->url() === 'https://api.resend.com/emails/batch'
                && $r->hasHeader('Authorization', 'Bearer re_test_key')
                && preg_match('/^crm-c'.$c->id.'-[a-f0-9-]{36}$/', $r->header('Idempotency-Key')[0])
                && count($r->data()) === 10 // 600/h = 10 per minute
                && $first['from'] === 'Example <info@example.test>'
                && $first['reply_to'] === 'info@example.test'
                && $first['to'] === ['u1@example.test']
                && $first['subject'] === 'Hello N1'
                && str_contains($first['html'], '<p>Hi N1</p>')
                && str_contains($first['html'], 'https://example.test/api/crm/unsubscribe/')
                && str_contains($first['text'], 'Unsubscribe: https://example.test/api/crm/unsubscribe/')
                && str_contains($first['html'], 'Pre') // preheader injected
                && $first['headers']['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click'
                && preg_match('#^<https://example\.test/api/crm/unsubscribe/[A-Za-z0-9]{40}\?c='.$c->id.'>$#', $first['headers']['List-Unsubscribe'])
                && in_array(['name' => 'crm_campaign', 'value' => (string) $c->id], $first['tags'], true);
        });
        $this->assertSame(10, CampaignSend::where('status', 'sent')->whereNotNull('resend_id')->count());
        $this->assertSame(15, CampaignSend::where('status', 'pending')->count());

        // same minute: nothing more (pacing)
        $this->runner()->tick();
        Http::assertSentCount(1);

        Carbon::setTestNow(now()->addMinute());
        $this->runner()->tick();
        Carbon::setTestNow(now()->addMinute());
        $this->runner()->tick();
        $this->assertSame(25, CampaignSend::where('status', 'sent')->count());
        Carbon::setTestNow(now()->addMinute());
        $this->runner()->tick();
        $this->assertSame('sent', $c->fresh()->status);
        $this->assertNotNull($c->fresh()->finished_at);
        Http::assertSentCount(3);
    }

    public function test_batches_never_exceed_100(): void
    {
        $this->fakeResend();
        $this->contacts(130);
        $c = $this->campaign(['rate_per_hour' => 100000]);
        $this->runner()->start($c);
        $this->runner()->tick();
        Http::assertSent(fn (Request $r) => count($r->data()) === 100);
        $this->assertSame(30, CampaignSend::where('status', 'pending')->count());
    }

    public function test_slow_rates_send_one_email_every_few_minutes(): void
    {
        $this->fakeResend();
        $this->contacts(3);
        $c = $this->campaign(['rate_per_hour' => 20]); // one every 3 minutes
        $this->runner()->start($c);
        $this->runner()->tick();
        Carbon::setTestNow(now()->addMinutes(2));
        $this->runner()->tick();
        $this->assertSame(1, CampaignSend::where('status', 'sent')->count());
        Carbon::setTestNow(now()->addMinute());
        $this->runner()->tick();
        $this->assertSame(2, CampaignSend::where('status', 'sent')->count());
    }

    public function test_contacts_that_unsubscribed_after_the_start_are_skipped(): void
    {
        $this->fakeResend();
        [$a, $b] = $this->contacts(2);
        $c = $this->campaign();
        $this->runner()->start($c);
        $a->suppress('unsubscribed', 'unsubscribed');
        $this->runner()->tick();
        Http::assertSent(fn (Request $r) => count($r->data()) === 1 && $r->data()[0]['to'] === [$b->email]);
        $this->assertSame('skipped', CampaignSend::where('contact_id', $a->id)->value('status'));
    }

    public function test_rate_limit_and_server_errors_release_the_batch_with_backoff_and_reuse_the_key(): void
    {
        $this->contacts(2);
        $c = $this->campaign();
        $this->runner()->start($c);
        Queue::fake();
        $this->runner()->tick();
        $batchKey = CampaignSend::value('batch_key');
        $this->assertNotNull($batchKey);
        Queue::assertPushed(SendCampaignBatch::class);

        $keys = [];
        Http::fake(['api.resend.com/emails/batch' => Http::sequence()
            ->push(['name' => 'rate_limit_exceeded'], 429, ['Retry-After' => '7'])
            ->push(['name' => 'internal_server_error'], 500)
            ->push(['data' => [['id' => 'em_a'], ['id' => 'em_b']]], 200)]);
        Http::globalRequestMiddleware(function ($request) use (&$keys) {
            $keys[] = $request->getHeaderLine('Idempotency-Key');

            return $request;
        });

        $job = (new SendCampaignBatch($c->id, $batchKey))->withFakeQueueInteractions();
        $job->handle(app(\App\Services\Crm\ResendClient::class), app(\App\Services\Crm\MessageBuilder::class));
        $job->assertReleased(delay: 7);
        $this->assertSame(2, CampaignSend::where('status', 'queued')->count());

        $job = (new SendCampaignBatch($c->id, $batchKey))->withFakeQueueInteractions();
        $job->handle(app(\App\Services\Crm\ResendClient::class), app(\App\Services\Crm\MessageBuilder::class));
        $job->assertReleased();

        $job = (new SendCampaignBatch($c->id, $batchKey))->withFakeQueueInteractions();
        $job->handle(app(\App\Services\Crm\ResendClient::class), app(\App\Services\Crm\MessageBuilder::class));
        $job->assertNotReleased();
        $this->assertEqualsCanonicalizing(['em_a', 'em_b'], CampaignSend::pluck('resend_id')->all());
        $this->assertCount(1, array_unique($keys), 'every retry of a batch uses the same Idempotency-Key');
        $this->assertSame('crm-c'.$c->id.'-'.$batchKey, $keys[0]);
    }

    public function test_a_finished_batch_job_is_a_no_op_when_run_again(): void
    {
        $this->fakeResend();
        $this->contacts(2);
        $c = $this->campaign();
        $this->runner()->start($c);
        $this->runner()->tick();
        $key = CampaignSend::value('batch_key');
        Http::assertSentCount(1);
        (new SendCampaignBatch($c->id, $key))->handle(app(\App\Services\Crm\ResendClient::class), app(\App\Services\Crm\MessageBuilder::class));
        Http::assertSentCount(1);
    }

    public function test_validation_errors_fail_the_batch_without_retry(): void
    {
        Http::fake(['api.resend.com/emails/batch' => Http::response(['name' => 'validation_error', 'message' => 'bad from'], 422)]);
        $this->contacts(2);
        $c = $this->campaign();
        $this->runner()->start($c);
        $this->runner()->tick();
        $this->assertSame(2, CampaignSend::where('status', 'failed')->count());
        $this->assertSame('paused', $c->fresh()->status);
        $this->assertStringContainsString('422', (string) $c->fresh()->paused_reason);
    }

    public function test_pause_resume_and_cancel(): void
    {
        $this->fakeResend();
        $this->contacts(30);
        $c = $this->campaign();
        $this->runner()->start($c);
        $this->runner()->pause($c, 'manual');
        $this->runner()->tick();
        Http::assertNothingSent();
        $this->assertSame('paused', $c->fresh()->status);

        $this->runner()->resume($c->fresh());
        $this->runner()->tick();
        Http::assertSentCount(1);

        $this->runner()->cancel($c->fresh());
        $this->assertSame('cancelled', $c->fresh()->status);
        $this->assertSame(20, CampaignSend::where('status', 'cancelled')->count());
        Carbon::setTestNow(now()->addMinutes(5));
        $this->runner()->tick();
        Http::assertSentCount(1);
    }

    public function test_scheduled_campaign_starts_at_its_time(): void
    {
        $this->fakeResend();
        $this->contacts(2);
        $c = $this->campaign();
        $this->runner()->schedule($c, now()->addHour());
        $this->assertSame('scheduled', $c->fresh()->status);
        $this->runner()->tick();
        Http::assertNothingSent();
        Carbon::setTestNow(now()->addHour());
        $this->runner()->tick();
        $this->assertSame('sending', $c->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_unresolved_placeholders_and_copy_markers_block_sending(): void
    {
        $this->contacts(1);
        $c = $this->campaign(['html' => '<p>{{ account.address }} [[TODO_LINK]]</p><a href="{{unsubscribe_link}}">u</a>']);
        $problems = $this->runner()->problems($c);
        $this->assertTrue(collect($problems)->contains(fn ($p) => str_contains($p, 'account.address')));
        $this->assertTrue(collect($problems)->contains(fn ($p) => str_contains($p, '[[TODO_LINK]]')));
        $this->expectException(RuntimeException::class);
        $this->runner()->start($c);
    }

    public function test_html_without_unsubscribe_link_gets_a_footer(): void
    {
        $this->fakeResend();
        $this->contacts(1);
        $c = $this->campaign(['html' => '<html><body><p>Hi</p></body></html>', 'text' => 'Hi']);
        $this->runner()->start($c);
        $this->runner()->tick();
        Http::assertSent(fn (Request $r) => str_contains($r->data()[0]['html'], '/api/crm/unsubscribe/')
            && str_contains($r->data()[0]['text'], '/api/crm/unsubscribe/'));
    }

    public function test_test_send_goes_to_one_address_and_creates_no_sends(): void
    {
        $this->fakeResend();
        $c = $this->campaign();
        $id = $this->runner()->testSend($c, 'Owner@Example.test');
        $this->assertSame('em_1', $id);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.resend.com/emails'
            && $r->data()['to'] === ['owner@example.test']
            && str_starts_with($r->data()['subject'], '[TEST] ')
            && ! isset($r->data()['headers']['List-Unsubscribe-Post']));
        $this->assertSame(0, CampaignSend::count());
        $this->assertSame('draft', $c->fresh()->status);
    }

    public function test_test_send_of_an_unsaved_campaign_has_no_empty_tag(): void
    {
        $this->fakeResend();
        $c = new Campaign(['name' => 'One-off', 'subject' => 'Hi', 'html' => '<p>x</p>']);
        $this->runner()->testSend($c, 'owner@example.test');
        Http::assertSent(function (Request $r) {
            $tags = collect($r->data()['tags'] ?? []);

            return $r->url() === 'https://api.resend.com/emails'
                && $tags->every(fn ($t) => (string) ($t['value'] ?? '') !== '')
                && ! $tags->contains('name', 'crm_campaign')
                && $tags->contains(fn ($t) => $t['name'] === 'crm_test' && $t['value'] === '1');
        });
        $this->assertSame(0, Campaign::count(), 'nothing saved');
    }

    public function test_tick_does_nothing_when_crm_is_disabled(): void
    {
        $this->fakeResend();
        $this->contacts(2);
        $c = $this->campaign();
        $this->runner()->start($c);
        config(['crm.enabled' => false]);
        $this->artisan('crm:tick')->assertSuccessful();
        Http::assertNothingSent();
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\AddMailSubscriber;
use App\Models\Crm\Contact;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\CrmTestCase;

/**
 * Site newsletter form (POST /subscribe) with CRM_NEWSLETTER=crm: double opt-in. New address → pending contact +
 * confirmation email through Resend; /api/crm/confirm/{token} (GET page, POST confirm) → subscribed with consent_at.
 * Suppressed addresses are never resubscribed silently; Sender.net stays available as a fallback driver.
 */
class CrmNewsletterTest extends CrmTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['crm.newsletter' => 'crm', 'crm.newsletter_source' => 'site-form']);
        Http::preventStrayRequests();
        Http::fake(['api.resend.com/emails' => Http::response(['id' => 'em_confirm'])]);
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    public function test_new_address_gets_a_pending_contact_and_one_confirmation_email(): void
    {
        $this->postJson('/subscribe', ['email' => 'New@Example.test'])->assertOk()->assertJson(['ok' => true]);
        $c = Contact::where('email', 'new@example.test')->firstOrFail();
        $this->assertSame('pending', $c->status);
        $this->assertSame('site-form', $c->source);
        $this->assertNotNull($c->confirm_token);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.resend.com/emails'
            && $r->data()['to'] === ['new@example.test']
            && str_contains($r->data()['html'], 'https://example.test/api/crm/confirm/'.$c->confirm_token)
            && str_contains($r->data()['text'], '/api/crm/confirm/'.$c->confirm_token));

        // a second submit right away does not send another email
        $this->postJson('/subscribe', ['email' => 'new@example.test'])->assertOk();
        Http::assertSentCount(1);
        Carbon::setTestNow(now()->addMinutes(11));
        $this->postJson('/subscribe', ['email' => 'new@example.test'])->assertOk();
        Http::assertSentCount(2);
        Carbon::setTestNow();
    }

    public function test_confirm_page_then_post_subscribes(): void
    {
        $this->postJson('/subscribe', ['email' => 'c@example.test'])->assertOk();
        $c = Contact::where('email', 'c@example.test')->first();
        $this->get('/api/crm/confirm/'.$c->confirm_token)->assertOk()->assertSee('<form', false);
        $this->assertSame('pending', $c->fresh()->status, 'GET (mail scanners) never confirms');
        $this->post('/api/crm/confirm/'.$c->confirm_token)->assertOk()->assertSee('subscribed');
        $c->refresh();
        $this->assertSame('subscribed', $c->status);
        $this->assertNotNull($c->consent_at);
        $this->assertNotNull($c->confirmed_at);
        $this->assertNull($c->confirm_token);
    }

    public function test_existing_subscribers_and_hard_suppressions_get_no_email(): void
    {
        Contact::create(['email' => 's@example.test', 'status' => 'subscribed']);
        Contact::create(['email' => 'b@example.test', 'status' => 'bounced']);
        Contact::create(['email' => 'k@example.test', 'status' => 'complained']);
        foreach (['s', 'b', 'k'] as $x) {
            $this->postJson('/subscribe', ['email' => "{$x}@example.test"])->assertOk();
        }
        Http::assertNothingSent();
        $this->assertSame('bounced', Contact::where('email', 'b@example.test')->value('status'));
    }

    public function test_unsubscribed_address_can_opt_in_again_only_by_confirming(): void
    {
        $c = Contact::create(['email' => 'u@example.test', 'status' => 'unsubscribed', 'unsubscribed_at' => now()]);
        $this->postJson('/subscribe', ['email' => 'u@example.test'])->assertOk();
        Http::assertSentCount(1);
        $c->refresh();
        $this->assertSame('unsubscribed', $c->status);
        $this->post('/api/crm/confirm/'.$c->confirm_token)->assertOk();
        $this->assertSame('subscribed', $c->fresh()->status);
    }

    public function test_classic_form_post_redirects_home(): void
    {
        $this->post('/subscribe', ['email' => 'r@example.test'])->assertRedirect('/');
    }

    public function test_invalid_email_is_rejected(): void
    {
        $this->postJson('/subscribe', ['email' => 'nope'])->assertStatus(422);
        $this->assertSame(0, Contact::count());
    }

    public function test_sender_driver_keeps_the_legacy_job(): void
    {
        config(['crm.newsletter' => 'sender']);
        Queue::fake();
        \Illuminate\Support\Facades\Schema::create('subscribers', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email');
            $t->string('flow_address')->nullable();
            $t->string('discord')->nullable();
            $t->string('twitter')->nullable();
            $t->timestamps();
        });
        $this->postJson('/subscribe', ['email' => 'legacy@example.test'])->assertOk();
        Queue::assertPushed(AddMailSubscriber::class);
        $this->assertSame(0, Contact::count());
    }

    public function test_unknown_confirm_token_is_404(): void
    {
        $this->get('/api/crm/confirm/'.str_repeat('z', 40))->assertNotFound();
    }
}

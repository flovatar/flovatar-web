<?php

namespace Tests\Feature;

use App\Models\Crm\Contact;
use App\Models\Crm\CrmEvent;
use Tests\CrmTestCase;

/**
 * Public unsubscribe endpoint (/api/crm/unsubscribe/{token}, reachable through the Worker's /api proxy):
 * GET = confirmation page (never unsubscribes: link scanners), POST = RFC 8058 one-click (no CSRF/session), idempotent.
 */
class CrmUnsubscribeTest extends CrmTestCase
{
    public function test_get_shows_a_confirm_page_and_changes_nothing(): void
    {
        $c = Contact::create(['email' => 'a@example.test', 'status' => 'subscribed']);
        $r = $this->get('/api/crm/unsubscribe/'.$c->unsubscribe_token);
        $r->assertOk()->assertSee('Unsubscribe')->assertSee('<form', false);
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $r->headers->get('X-Robots-Tag'));
        $this->assertSame('subscribed', $c->fresh()->status);
        $r->assertDontSee('a@example.test');
    }

    public function test_one_click_post_unsubscribes_without_csrf_and_is_idempotent(): void
    {
        $c = Contact::create(['email' => 'a@example.test', 'status' => 'subscribed']);
        $url = '/api/crm/unsubscribe/'.$c->unsubscribe_token.'?c=7';
        $this->call('POST', $url, ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $c->refresh();
        $this->assertSame('unsubscribed', $c->status);
        $this->assertNotNull($c->unsubscribed_at);
        $this->assertSame('unsubscribed', $c->last_event);
        $first = $c->unsubscribed_at;

        $this->call('POST', $url, ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertEquals($first, $c->fresh()->unsubscribed_at);
        $this->assertSame(1, CrmEvent::where('type', 'unsubscribed')->count());
        $this->assertSame(7, CrmEvent::where('type', 'unsubscribed')->first()->data['campaign_id']);
    }

    public function test_stronger_suppression_is_kept(): void
    {
        $c = Contact::create(['email' => 'b@example.test', 'status' => 'complained']);
        $this->post('/api/crm/unsubscribe/'.$c->unsubscribe_token)->assertOk();
        $this->assertSame('complained', $c->fresh()->status);
    }

    public function test_unknown_token_is_404(): void
    {
        $this->get('/api/crm/unsubscribe/'.str_repeat('x', 40))->assertNotFound();
        $this->post('/api/crm/unsubscribe/'.str_repeat('x', 40))->assertNotFound();
    }

    public function test_the_link_in_test_emails_explains_itself(): void
    {
        $this->get('/api/crm/unsubscribe/test-email')->assertOk()->assertSee('test email')->assertDontSee('<form', false);
        $this->post('/api/crm/unsubscribe/test-email')->assertOk()->assertSee('test email');
    }
}

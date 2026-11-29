<?php

namespace Tests\Feature;

use Tests\CrmTestCase;

/**
 * Admin panel (/admin, Filament): only an admin WALLET session (Stealth::adminWalletSession: an account-proof login
 * of an address in STEALTH_ADMIN_ADDRESSES) gets in. Guests, other wallets and passkey sessions of an admin address
 * get a plain 404 (no login page, no trace of the panel). Responses are private and noindex.
 */
class CrmPanelTest extends CrmTestCase
{
    public function test_guest_gets_404_without_login_redirect(): void
    {
        $this->get('/admin')->assertNotFound();
        $this->get('/admin/login')->assertNotFound();
    }

    public function test_anonymous_404_sets_no_cookies(): void
    {
        config(['session.driver' => 'file']);
        $r = $this->get('/admin/campaigns');
        $r->assertNotFound();
        $this->assertSame([], $r->headers->getCookies(), 'a 404 that starts a session would reveal the panel');
    }

    public function test_non_admin_wallet_gets_404(): void
    {
        $this->asWallet(self::OTHER)->get('/admin')->assertNotFound();
    }

    public function test_passkey_session_of_an_admin_address_gets_404(): void
    {
        $this->passkeySession(self::ADMIN)->get('/admin')->assertNotFound();
    }

    public function test_admin_wallet_sees_the_dashboard_private_and_noindex(): void
    {
        $r = $this->asAdmin()->get('/admin');
        $r->assertOk();
        $this->assertStringContainsString('noindex', (string) $r->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $r->headers->get('Cache-Control'));
    }

    public function test_panel_is_404_for_admins_too_when_crm_is_disabled(): void
    {
        config(['crm.enabled' => false]);
        $this->asAdmin()->get('/admin')->assertNotFound();
    }

    public function test_admin_can_open_every_resource_index_and_create_page(): void
    {
        $this->asAdmin();
        foreach (['/admin/contacts', '/admin/contacts/create', '/admin/contact-lists', '/admin/contact-lists/create',
            '/admin/campaigns', '/admin/campaigns/create', '/admin/tags'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_dashboard_widgets_and_campaign_page_with_preview(): void
    {
        $this->asAdmin();
        \App\Models\Crm\Contact::create(['email' => 'a@example.test', 'status' => 'subscribed']);
        $c = \App\Models\Crm\Campaign::create(['name' => 'Issue', 'subject' => 'Hi', 'html' => '<html><body><p>Hello {{first_name}}</p></body></html>']);
        $this->get('/admin')->assertOk()->assertSee('Subscribed');
        $this->get('/admin/campaigns/'.$c->id)->assertOk()->assertSee('srcdoc', false)->assertSee('Hello Alex')->assertSee('Send test');
        $this->get('/admin/campaigns')->assertOk()->assertSee('Issue');
    }

    public function test_campaign_actions_test_send_schedule_pause_resume_cancel(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'api.resend.com/emails' => \Illuminate\Support\Facades\Http::response(['id' => 'em_t']),
            'api.resend.com/emails/batch' => fn ($r) => \Illuminate\Support\Facades\Http::response(['data' => array_map(fn () => ['id' => 'em_'.uniqid()], $r->data())]),
        ]);
        $this->asAdmin();
        \App\Models\Crm\Contact::create(['email' => 'a@example.test', 'status' => 'subscribed']);
        $c = \App\Models\Crm\Campaign::create(['name' => 'Issue', 'subject' => 'Hi', 'html' => '<p>x</p>']);
        $page = \App\Filament\Resources\Campaigns\Pages\ViewCampaign::class;

        \Livewire\Livewire::test($page, ['record' => $c->id])->callAction('testSend', data: ['email' => 'me@example.test'])->assertNotified('Test email sent to me@example.test');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->url() === 'https://api.resend.com/emails' && $r->data()['to'] === ['me@example.test']);

        \Livewire\Livewire::test($page, ['record' => $c->id])->callAction('schedule', data: ['scheduled_at' => now()->addDay()->format('Y-m-d H:i:s')]);
        $this->assertSame('scheduled', $c->fresh()->status);
        \Livewire\Livewire::test($page, ['record' => $c->id])->callAction('sendNow');
        $this->assertSame('sending', $c->fresh()->status);
        \Livewire\Livewire::test($page, ['record' => $c->id])->callAction('pause');
        $this->assertSame('paused', $c->fresh()->status);
        \Livewire\Livewire::test($page, ['record' => $c->id])->callAction('resume', data: ['disable_breaker' => false]);
        $this->assertSame('sending', $c->fresh()->status);
        \Livewire\Livewire::test($page, ['record' => $c->id])->callAction('cancel');
        $this->assertSame('cancelled', $c->fresh()->status);
    }

    public function test_create_campaign_through_the_form(): void
    {
        $this->asAdmin();
        \Livewire\Livewire::test(\App\Filament\Resources\Campaigns\Pages\CreateCampaign::class)
            ->fillForm(['name' => 'From form', 'subject' => 'S', 'html' => '<p>x</p>', 'breaker_enabled' => true])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame('draft', \App\Models\Crm\Campaign::where('name', 'From form')->value('status'));
    }
}

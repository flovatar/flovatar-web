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

    public function test_non_admin_wallet_gets_404(): void
    {
        $this->actingAs($this->walletUser(self::OTHER))->get('/admin')->assertNotFound();
    }

    public function test_passkey_session_of_an_admin_address_gets_404(): void
    {
        $this->passkeySession(self::ADMIN)->get('/admin')->assertNotFound();
    }

    public function test_admin_wallet_sees_the_dashboard_private_and_noindex(): void
    {
        $r = $this->actingAs($this->walletUser(self::ADMIN))->get('/admin');
        $r->assertOk();
        $this->assertStringContainsString('noindex', (string) $r->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $r->headers->get('Cache-Control'));
    }

    public function test_panel_is_404_for_admins_too_when_crm_is_disabled(): void
    {
        config(['crm.enabled' => false]);
        $this->actingAs($this->walletUser(self::ADMIN))->get('/admin')->assertNotFound();
    }

    public function test_admin_can_open_every_resource_index_and_create_page(): void
    {
        $this->actingAs($this->walletUser(self::ADMIN));
        foreach (['/admin/contacts', '/admin/contacts/create', '/admin/contact-lists', '/admin/contact-lists/create',
            '/admin/campaigns', '/admin/campaigns/create', '/admin/tags'] as $url) {
            $this->get($url)->assertOk();
        }
    }
}

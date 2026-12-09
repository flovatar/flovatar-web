<?php

namespace Tests\Feature;

use App\Models\Crm\Contact;
use App\Models\Crm\ContactList;
use App\Support\Chain;
use App\Support\PortalPage;
use App\Support\SolanaPointers;
use App\Support\Stealth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\CrmTestCase;

/**
 * flovatar.com/portal (PORTAL_PAGE_MODE, App\Support\PortalPage, PortalPageController, docs/PORTAL-PAGE.md):
 * off = 404 + no nav item; tease / live / paused markup per the spec copy; the notify form → CRM double opt-in
 * (list portal-notify, tag portal, source portal-<mode>), validation, honeypot and limits. In-memory SQLite.
 */
class PortalPageTest extends CrmTestCase
{
    private const BANNED = ['leaving', 'evacuat', 'last chance', 'shut down', 'shutdown', 'deadline', 'before it\'s too late', '$', 'USD', 'seed phrase'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'portal_page.mode' => 'off',
            'portal_page.stealth_mode' => '',
            'portal_page.test_run_url' => 'https://solana.flovatar.com',
            'portal_page.crossing_url' => '',
            'portal_page.card_funding' => false,
            'portal_page.og_tease' => '',
            'portal_page.og_live' => '',
            'portal_page.reveals' => ['fub' => '', 'desiglicious' => ''],
            'solana_site.hosts' => [],
            'solana_site.url' => '',
            'solana_site.flow_pill' => false,
            'solana_site.flow_crosslinks' => false,
            'solana_pointers.enabled' => false,
            'solana_pointers.url' => 'https://solana.flovatar.com',
            'solana_pointers.portal_url' => 'https://solana.flovatar.com/',
            'stealth.features.site_v2' => null,
            'crm.newsletter' => 'crm',
        ]);
        Http::preventStrayRequests();
        Http::fake(['api.resend.com/emails' => Http::response(['id' => 'em_confirm'])]);
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        RateLimiter::clear('x');
    }

    private function mode(string $mode): void
    {
        config(['portal_page.mode' => $mode]);
    }

    private function main(string $html): string
    {
        $a = strpos($html, '<div class="pp ');
        $this->assertNotFalse($a, 'page wrapper');

        return substr($html, $a, strrpos($html, '</main>') - $a);
    }

    public function test_off_is_a_404_with_no_nav_item_and_the_old_portal_links(): void
    {
        $this->assertStringContainsString("env('PORTAL_PAGE_MODE', 'off')", file_get_contents(base_path('config/portal_page.php')));
        $this->assertSame('off', PortalPage::mode());
        $this->get('/portal')->assertNotFound();
        $this->postJson('/portal/notify', ['email' => 'a@example.test', 'consent' => 1])->assertNotFound();
        $this->assertSame(0, Contact::count());
        foreach ([false, true] as $v2) {
            config(['stealth.features.site_v2' => $v2 ? 'on' : null, 'solana_pointers.enabled' => true]);
            $html = $this->get('/privacy')->assertOk()->getContent();
            $this->assertStringNotContainsString('The Portal</a>', $html);
            $this->assertStringNotContainsString('data-portal-page', $html);
            $this->assertStringContainsString('href="https://solana.flovatar.com/" data-chain-portal', $html, 'pill keeps the Solana Portal link');
        }
        $this->assertSame('https://solana.flovatar.com/', PortalPage::url());
        $this->assertSame('https://solana.flovatar.com/', SolanaPointers::portalUrl());
        $this->assertSame('https://solana.flovatar.com/', SolanaPointers::portalHref());
    }

    public function test_unknown_mode_counts_as_off(): void
    {
        $this->mode('open');
        $this->get('/portal')->assertNotFound();
    }

    /** PORTAL_PAGE_REDIRECT (devnet rehearsal, plan D-R11): the Flow staging host sends /portal to the Solana Portal. */
    public function test_off_with_redirect_sends_portal_to_the_solana_portal(): void
    {
        config(['portal_page.redirect' => 'https://solana.flovatar.com/portal']);
        $this->get('/portal')->assertStatus(302)->assertRedirect('https://solana.flovatar.com/portal');
        // still off everywhere else: no nav item, no notify
        $this->postJson('/portal/notify', ['email' => 'a@example.test', 'consent' => 1])->assertNotFound();
        $this->assertStringNotContainsString('data-portal-page', $this->get('/privacy')->assertOk()->getContent());
        // a live mode wins over the redirect; junk is ignored; never on the Solana host
        $this->mode('tease');
        $this->get('/portal')->assertOk();
        $this->mode('off');
        config(['portal_page.redirect' => 'javascript:alert(1)']);
        $this->get('/portal')->assertNotFound();
        config(['portal_page.redirect' => 'https://solana.flovatar.com/portal', 'solana_site.hosts' => ['solana.example.test']]);
        $this->get('http://solana.example.test/portal')->assertNotFound();
    }

    public function test_tease(): void
    {
        $this->mode('tease');
        $res = $this->get('/portal')->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('<title>The Portal · Flovatar</title>', $html);
        $this->assertStringContainsString('content="The terraforming expedition found a new home on the other side. The Portal opens with the Solana mainnet launch, targeted for January–February 2027. Try the test run now."', $html);
        $this->assertStringContainsString('<meta property="og:title" content="The Portal · Flovatar" />', $html);
        $this->assertStringContainsString('/css/portal-page.css', $html);
        $this->assertStringContainsString('/js/portal-page.js', $html);
        $page = $this->main($html);
        foreach (['CONTACT RESTORED', '<h1 class="pp-h1">The Portal</h1>', 'href="#notify" data-pp-cta="notify">Get notified</a>',
            'href="https://solana.flovatar.com" data-pp-cta="test-run">Try the test run</a>', 'Feel it first: the test run',
            'Open the test run</a>', 'Get a ping when it opens', 'placeholder="you@example.com"', 'name="hp"',
            'Email me when the Portal opens. I also get the Flovatar newsletter. One click to unsubscribe.', 'Notify me</button>',
            'The way through opens with the Solana mainnet launch, targeted for January–February 2027.</p>',
            "The crossing is targeted for January–February 2027, with the Solana mainnet launch. Get notified above and we'll ping you the day it opens.", 'In real life, the other side is <strong>Solana</strong>.',
            'One way, one to one', 'No rush', 'Nobody is left behind', 'Only here', 'never ask for your seed or recovery phrase',
            'data-phase="idle"'] as $s) {
            $this->assertStringContainsString($s, $page, $s);
        }
        foreach (['Start crossing', 'How it works', 'How long does a crossing take?', 'pp-banner', 'anniversary', 'CONTACT CONFIRMED'] as $s) {
            $this->assertStringNotContainsString($s, $page, $s);
        }
        $this->assertSame(8, substr_count($page, '<details class="pp-qa">'));
        $this->assertSame(1, substr_count($html, 'id="nav-portal"'), 'nav item (v1 nav)');
        $this->assertStringContainsString('<li class="active " id="nav-portal" data-portal-page="nav"><a href="http://localhost/portal">The Portal</a></li>', $html);
        $this->assertStringContainsString('public', (string) $res->headers->get('Cache-Control'), 'anonymous page is edge-cacheable');
    }

    /** S11 (16 Dec 2026): the Portal is announced, the crossing opens with mainnet (PORTAL_PAGE_OPENS); notify stays. */
    public function test_announced(): void
    {
        $this->mode('announced');
        $this->assertSame('announced', PortalPage::mode());
        $this->assertTrue(PortalPage::acceptsNotify());
        config(['portal_page.og_tease' => 'https://cdn.example.test/tease.png']);
        $res = $this->get('/portal')->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('<title>The Portal · Flovatar</title>', $html);
        $this->assertStringContainsString('content="The expedition made it to the other side: Solana. Crossing not open yet: targeted for January–February 2027, with the Solana mainnet launch. Explore the test site today."', $html);
        $this->assertStringContainsString('<meta property="og:image" content="https://cdn.example.test/tease.png" />', $html, 'announced falls back to the tease still');
        $page = $this->main($html);
        foreach (['<div class="pp pp--announced" data-portal-page="announced">', 'CONTACT CONFIRMED', '<h1 class="pp-h1">The Portal</h1>',
            '<p class="pp-status" data-pp-status><strong>Crossing not open yet.</strong> Targeted for January–February 2027, with the Solana mainnet launch.</p>',
            'href="#notify" data-pp-cta="notify">Get notified</a>', 'href="https://solana.flovatar.com" data-pp-cta="test-run">Explore the test site</a>',
            'data-pp-cta="test-run-2">Explore the test site</a>',
            'Nothing to do today. Your Flovatar keeps working at home on Flow.', 'Explore the other side today: the test site',
            'nothing carries over to mainnet', 'data-pp-notify', 'Get a ping when it opens',
            "Not yet: the crossing is targeted for January–February 2027, with the Solana mainnet launch. Get notified above and we'll ping you the day it opens.",
            'What about the Islands and TerraKits?', 'arrive with mainnet', 'One way, one to one', 'Only here', 'data-phase="idle"'] as $s) {
            $this->assertStringContainsString($s, $page, $s);
        }
        foreach (['FUB', 'Desiglicious', 'Start crossing', 'How it works', 'Before you cross', 'How long does a crossing take?', 'pp-banner', 'The Portal is open',
            "It's open, and it stays open.", 'anniversary', '16 DEC', 'Pack Rewind', 'testnet.flovatar.com', 'soon', 'early next year', 'Open the test run'] as $s) {
            $this->assertStringNotContainsStringIgnoringCase($s, $page, $s);
        }
        $this->assertSame(9, substr_count($page, '<details class="pp-qa">'));
        $this->assertStringContainsString('id="nav-portal" data-portal-page="nav"', $html, 'nav item');
        $this->assertStringContainsString('public', (string) $res->headers->get('Cache-Control'), 'edge-cacheable');

        // the words for "when" come from config (change on 1 Jan without a deploy); own og still wins
        config(['portal_page.opens_when' => 'February 2027', 'portal_page.og_announced' => 'https://cdn.example.test/ann.png']);
        $html = $this->get('/portal')->getContent();
        $this->assertStringContainsString('<strong>Crossing not open yet.</strong> Targeted for February 2027, with the Solana mainnet launch.', $html);
        $this->assertStringNotContainsString('January–February', $html);
        $this->assertStringContainsString('content="https://cdn.example.test/ann.png"', $html);

        // notify works in announced mode, source portal-announced
        $this->postJson('/portal/notify', ['email' => 'ann@example.test', 'consent' => 1])->assertOk()->assertJson(['state' => 'done']);
        $this->assertSame('portal-announced', Contact::where('email', 'ann@example.test')->value('source'));
    }

    /**
     * Campaign reveals (PORTAL_PAGE_REVEAL_FUB_AT / _DESIGLICIOUS_AT): on 16 Dec the not-yet-open page talks only about the
     * Portal, the other side and the Islands/TerraKits; the FUB appears from S12, Desiglicious from S13, by time alone.
     */
    public function test_fub_and_desiglicious_only_from_their_reveal_beats(): void
    {
        $this->mode('announced');
        $fubAt = '2026-12-18T17:00:00Z';
        $desigAt = '2026-12-20T17:00:00Z';
        $html = fn () => $this->get('/portal')->assertOk()->getContent();
        $page = fn () => strip_tags($this->main($html()));
        try {
            // default (unset) = never named, whatever the date
            $this->travelTo(\Carbon\Carbon::parse('2027-01-01T00:00:00Z'));
            $p = $page();
            $this->assertStringNotContainsString('FUB', $p);
            $this->assertStringNotContainsString('Desiglicious', $p);

            config(['portal_page.reveals' => ['fub' => $fubAt, 'desiglicious' => $desigAt]]);
            // S11, 16 Dec 17:00: Portal, other side, Islands/TerraKits, not open, test site, notify
            $this->travelTo(\Carbon\Carbon::parse('2026-12-16T17:00:00Z'));
            $h = $html();
            $this->assertStringNotContainsString('FUB', $h);
            $this->assertStringNotContainsString('Desiglicious', $h);
            $p = $page();
            foreach (['That\'s where Flovatar builds next, with more room to build: the Islands, where every TerraKit becomes an island, and more on the way.',
                'Flovatar\'s next chapter is built on Solana: the Asteroid Islands, where every TerraKit becomes an island, and more on the way.',
                'runs on Solana\'s test network: the Islands, the builders and the market, with test copies',
                'What about the Islands and TerraKits?', 'Every TerraKit becomes an island on the other side.',
                'Crossing not open yet.', 'Targeted for January–February 2027', 'Explore the test site', 'Get notified', 'other side'] as $s) {
                $this->assertStringContainsString($s, $p, $s);
            }
            // one second before S12: still nothing
            $this->travelTo(\Carbon\Carbon::parse('2026-12-18T16:59:59Z'));
            $this->assertStringNotContainsString('FUB', $page());

            // S12, 18 Dec 17:00: the FUB, Desiglicious still unnamed
            $this->travelTo(\Carbon\Carbon::parse($fubAt));
            $p = $page();
            $this->assertStringNotContainsString('Desiglicious', $p);
            foreach (['more room to build: the Islands, the FUB and more on the way.', 'built on Solana: the Asteroid Islands, the FUB and more on the way.',
                'the Islands, the FUB, the builders and the market', 'What about ĐUST, Islands and the FUB?'] as $s) {
                $this->assertStringContainsString($s, $p, $s);
            }
            $this->assertStringNotContainsString('What about the Islands and TerraKits?', $p);

            // S13, 20 Dec 17:00: the full line
            $this->travelTo(\Carbon\Carbon::parse($desigAt));
            $p = $page();
            $this->assertStringContainsString('more room to build: the Islands, the FUB, Desiglicious and the ĐUST economy.', $p);
            $this->assertStringContainsString('built on Solana: the Asteroid Islands, the FUB, Desiglicious and the ĐUST economy.', $p);

            // junk = not named; live always names everything
            config(['portal_page.reveals' => ['fub' => 'tomorrow', 'desiglicious' => 'yes']]);
            $this->assertStringNotContainsString('FUB', $page());
            $this->mode('live');
            $this->assertStringContainsString('the FUB, Desiglicious and the ĐUST economy', $page());
            $this->assertTrue(PortalPage::revealed('fub'));
        } finally {
            $this->travelBack();
        }
    }

    /** ?pp_at= previews another moment for stealth testers only, and that response is never shared. */
    public function test_reveal_preview_is_stealth_only(): void
    {
        $this->mode('announced');
        config(['portal_page.reveals' => ['fub' => '2026-12-18T17:00:00Z', 'desiglicious' => '2026-12-20T17:00:00Z']]);
        try {
            $this->travelTo(\Carbon\Carbon::parse('2026-12-16T17:00:00Z'));
            $res = $this->get('/portal?pp_at=2026-12-21T00:00:00Z')->assertOk();
            $this->assertStringNotContainsString('FUB', $this->main($res->getContent()), 'anonymous: the query is ignored');
            $this->assertStringContainsString('public', (string) $res->headers->get('Cache-Control'));
            $cookie = Stealth::makeCookie('s', null, 10);
            $res = $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())->get('/portal?pp_at=2026-12-21T00:00:00Z')->assertOk();
            $this->assertStringContainsString('the FUB, Desiglicious and the ĐUST economy', $this->main($res->getContent()));
            $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        } finally {
            $this->travelBack();
        }
    }

    public function test_nav_item_in_both_navigations_and_portal_links_go_to_the_page(): void
    {
        $this->mode('tease');
        foreach ([false, true] as $v2) {
            config(['stealth.features.site_v2' => $v2 ? 'on' : null, 'solana_pointers.enabled' => true]);
            $html = $this->get('/privacy')->assertOk()->getContent();
            $this->assertSame($v2, str_contains($html, 'class="v2-nav"'));
            $this->assertStringContainsString('id="nav-portal" data-portal-page="nav"><a href="http://localhost/portal">The Portal</a>', $html);
            $this->assertStringContainsString('href="http://localhost/portal" data-chain-portal', $html, 'pill "Visit the Portal"');
        }
        $this->assertSame(route('portal.page'), PortalPage::url());
        $this->assertSame(route('portal.page'), SolanaPointers::portalUrl());
        $this->assertSame(route('portal.page'), SolanaPointers::portalHref(), 'home Portal section + hero CTA, /dust');
        $this->assertSame('https://solana.flovatar.com/', PortalPage::crossingUrl(), 'crossing = the configured Portal URL');
    }

    public function test_live(): void
    {
        $this->mode('live');
        config(['portal_page.og_live' => 'https://cdn.example.test/live.png', 'solana_pointers.portal_url' => 'https://solana.flovatar.com/portal']);
        $html = $this->get('/portal')->assertOk()->getContent();
        $this->assertStringContainsString('<title>The Portal is open · Flovatar</title>', $html);
        $this->assertStringContainsString('<meta property="og:image" content="https://cdn.example.test/live.png" />', $html);
        $page = $this->main($html);
        foreach (['16 DEC 2021 &rarr; 16 DEC 2026', '<h1 class="pp-h1">The Portal is open</h1>',
            'href="https://solana.flovatar.com/portal" data-pp-cta="start">Start crossing</a>', 'href="#how" data-pp-cta="how">How it works</a>',
            "Nothing to do today if you're not ready. Your Flovatar keeps working at home.", 'Pick where you land',
            'Add a little SOL for the trip', 'Send SOL to the address shown', 'Pick your Flovatars', 'Approve one transaction from your Flow account',
            'Before you cross', "Unlist any Flovatar that's for sale", "It's open, and it stays open.", 'How long does a crossing take?',
            'What about ĐUST, Islands and the FUB?', 'Only here', 'data-phase="ready"'] as $s) {
            $this->assertStringContainsString($s, $page, $s);
        }
        foreach (['data-pp-notify', 'CONTACT RESTORED', 'pp-banner', 'disabled'] as $s) {
            $this->assertStringNotContainsString($s, $page, $s);
        }
        $this->assertSame(10, substr_count($page, '<details class="pp-qa">'));
        $this->postJson('/portal/notify', ['email' => 'a@example.test', 'consent' => 1])->assertNotFound();

        config(['portal_page.card_funding' => true, 'portal_page.crossing_url' => 'https://cross.example.test/']);
        $page = $this->main($this->get('/portal')->getContent());
        $this->assertStringContainsString('Add SOL with card or Apple Pay', $page);
        $this->assertStringContainsString('href="https://cross.example.test/" data-pp-cta="start"', $page);
    }

    public function test_paused(): void
    {
        $this->mode('paused');
        $page = $this->main($this->get('/portal')->assertOk()->getContent());
        foreach (['<div class="pp-banner" role="status">', 'The portal is closed for a moment. Anything mid-crossing finishes or is refunded automatically.',
            '<button class="pp-btn" type="button" disabled aria-disabled="true" data-pp-cta="start">Start crossing</button>',
            'data-pp-notify', 'Get a ping when it opens', 'How it works', 'Before you cross', 'Only here'] as $s) {
            $this->assertStringContainsString($s, $page, $s);
        }
        $this->assertStringNotContainsString('data-pp-cta="start">Start crossing</a>', $page);
        $this->assertStringNotContainsString("It's open, and it stays open.", $page);
        $this->assertStringNotContainsString('The Portal is open', $page);
    }

    public function test_copy_guardrails_in_every_mode(): void
    {
        foreach (['tease', 'announced', 'live', 'paused'] as $m) {
            $this->mode($m);
            $page = strip_tags($this->main($this->get('/portal')->getContent()));
            foreach (self::BANNED as $w) {
                $this->assertStringNotContainsStringIgnoringCase($w, $page, "{$m}: {$w}");
            }
            if (in_array($m, ['tease', 'announced'], true)) {
                foreach (['anniversary', 'soon', '16 dec', 'is open'] as $w) {
                    $this->assertStringNotContainsStringIgnoringCase($w, $page, "{$m} (not open yet): {$w}");
                }
            }
            $this->assertStringContainsString('Solana', $page, "{$m}: says Solana plainly");
        }
    }

    public function test_solana_host_never_serves_the_flow_page(): void
    {
        $this->mode('tease');
        config(['solana_site.hosts' => ['solana.example.test']]);
        $this->get('/portal')->assertOk();
        $this->get('http://solana.example.test/portal')->assertNotFound();
    }

    public function test_stealth_preview_mode(): void
    {
        $this->mode('tease');
        config(['portal_page.stealth_mode' => 'live']);
        $this->get('/portal')->assertOk()->assertSee('CONTACT RESTORED');
        $cookie = Stealth::makeCookie('s', null, 10);
        $res = $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())->get('/portal')->assertOk();
        $res->assertSee('The Portal is open');
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
    }

    public function test_notify_new_address_double_opt_in_list_and_tag(): void
    {
        $this->mode('tease');
        $this->postJson('/portal/notify', ['email' => 'New@Example.test', 'consent' => '1', 'hp' => ''])
            ->assertOk()->assertExactJson(['ok' => true, 'state' => 'done']);
        $c = Contact::where('email', 'new@example.test')->firstOrFail();
        $this->assertSame('pending', $c->status);
        $this->assertSame('portal-tease', $c->source);
        $this->assertNotNull($c->meta['portal_consent_at'] ?? null);
        $this->assertSame(['portal-notify'], $c->lists()->pluck('name')->all());
        $this->assertSame(ContactList::STATIC, $c->lists()->first()->type);
        $this->assertSame(['portal'], $c->tags()->pluck('name')->all());
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->data()['to'] === ['new@example.test'] && str_contains($r->data()['html'], '/api/crm/confirm/'.$c->confirm_token));

        // the same address again within the hour: same answer, nothing sent
        $this->postJson('/portal/notify', ['email' => 'new@example.test', 'consent' => 1])->assertOk()->assertJson(['state' => 'done']);
        Http::assertSentCount(1);
        $this->assertSame(1, ContactList::count());
    }

    public function test_notify_existing_subscriber_joins_the_list_without_a_second_opt_in(): void
    {
        $this->mode('paused');
        $old = Contact::create(['email' => 's@example.test', 'status' => 'subscribed', 'source' => 'site-form']);
        $this->postJson('/portal/notify', ['email' => 's@example.test', 'consent' => 1])->assertOk()->assertExactJson(['ok' => true, 'state' => 'already']);
        Http::assertNothingSent();
        $old->refresh();
        $this->assertSame('site-form', $old->source, 'source of existing contacts is kept');
        $this->assertSame(['portal-notify'], $old->lists()->pluck('name')->all());
    }

    public function test_notify_suppressed_address_gets_the_generic_answer_and_no_list(): void
    {
        $this->mode('tease');
        $b = Contact::create(['email' => 'b@example.test', 'status' => 'bounced']);
        $this->postJson('/portal/notify', ['email' => 'b@example.test', 'consent' => 1])->assertOk()->assertExactJson(['ok' => true, 'state' => 'done']);
        Http::assertNothingSent();
        $this->assertSame(0, $b->lists()->count());
    }

    public function test_notify_validation_and_honeypot(): void
    {
        $this->mode('tease');
        $this->postJson('/portal/notify', ['email' => 'not-an-email', 'consent' => 1])->assertStatus(422)->assertJson(['error' => 'invalid']);
        $this->postJson('/portal/notify', ['email' => 'a@b', 'consent' => 1])->assertStatus(422)->assertJson(['error' => 'invalid']);
        $this->postJson('/portal/notify', ['consent' => 1])->assertStatus(422)->assertJson(['error' => 'invalid']);
        $this->postJson('/portal/notify', ['email' => 'ok@example.test'])->assertStatus(422)->assertJson(['error' => 'consent']);
        $this->postJson('/portal/notify', ['email' => 'ok@example.test', 'consent' => 0])->assertStatus(422)->assertJson(['error' => 'consent']);
        $this->postJson('/portal/notify', ['email' => 'bot@example.test', 'consent' => 1, 'hp' => 'http://spam'])->assertOk()->assertJson(['state' => 'done']);
        $this->assertSame(0, Contact::count());
        Http::assertNothingSent();
    }

    public function test_notify_is_throttled_per_ip(): void
    {
        $this->mode('tease');
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/portal/notify', ['email' => "t{$i}@example.test", 'consent' => 1])->assertOk();
        }
        $this->postJson('/portal/notify', ['email' => 't6@example.test', 'consent' => 1])->assertStatus(429)->assertJson(['error' => 'busy']);
        $this->assertNull(Contact::where('email', 't6@example.test')->first());
        $this->travel(61)->seconds();
        $this->postJson('/portal/notify', ['email' => 't6@example.test', 'consent' => 1])->assertOk();
        // the hourly cap
        config(['portal_page.limits.per_minute' => 100, 'portal_page.limits.per_hour' => 7]);
        $this->postJson('/portal/notify', ['email' => 't7@example.test', 'consent' => 1])->assertOk();
        $this->postJson('/portal/notify', ['email' => 't8@example.test', 'consent' => 1])->assertStatus(429);
    }
}

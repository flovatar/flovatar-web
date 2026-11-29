<?php

namespace Tests;

use App\Models\User;
use App\Support\PasskeyLogin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared setup for the email CRM feature tests (App\Models\Crm, App\Services\Crm, Filament admin panel):
 * in-memory SQLite with the users, passkey and CRM tables, an admin wallet list and a fake Resend key.
 */
abstract class CrmTestCase extends TestCase
{
    protected const ADMIN = '0x989eaeed9ce94cd2';

    protected const OTHER = '0x336c3466f8c4ce50';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array',
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'headless.enabled' => false,
            'services.flow.network' => 'testnet',
            'stealth.admin_addresses' => [self::ADMIN],
            'app.url' => 'https://example.test',
            'crm.enabled' => true,
            'crm.public_url' => 'https://example.test',
            'crm.resend.key' => 're_test_key',
            'crm.resend.webhook_secret' => 'whsec_'.base64_encode('0123456789abcdef0123456789abcdef'),
            'crm.from_address' => 'info@example.test',
            'crm.from_name' => 'Example',
            'crm.reply_to' => 'info@example.test',
        ]);
        DB::purge('sqlite');
        // the app's throttle is Redis-backed (no Redis in unit tests)
        $this->withoutMiddleware(\App\Http\Middleware\ThrottleRequestsPerRoute::class);
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password')->nullable();
            $t->string('auth_type', 16)->nullable();
            $t->rememberToken();
            $t->timestamps();
        });
        foreach (['2026_11_25_100001_create_passkey_poc_tables.php', '2026_11_25_300001_passkey_hardening.php', '2026_11_29_300001_create_crm_tables.php'] as $m) {
            (require database_path('migrations/'.$m))->up();
        }
    }

    protected function walletUser(string $address): User
    {
        return User::create(['name' => $address, 'email' => $address, 'password' => 'x']);
    }

    /** Logged-in wallet session that also carries a session cookie (the panel 404s cookie-less requests first). */
    protected function asWallet(string $address): static
    {
        return $this->actingAs($this->walletUser($address))->withCookie((string) config('session.cookie'), 'test-session');
    }

    protected function asAdmin(): static
    {
        return $this->asWallet(self::ADMIN);
    }

    /** A logged-in passkey session for $address (PasskeyLogin::authType() = 'passkey'). */
    protected function passkeySession(string $address): static
    {
        $account = \App\Models\PasskeyAccount::create(['address' => $address, 'email' => 'pk@example.test', 'status' => 'active']);

        return $this->actingAs($this->walletUser($address))->withSession([PasskeyLogin::SESSION_ACCOUNT => $account->id])
            ->withCookie((string) config('session.cookie'), 'test-session');
    }
}

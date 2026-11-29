<?php

namespace Tests\Feature;

use App\Models\Crm\Contact;
use App\Models\Crm\Tag;
use App\Services\Crm\ContactImporter;
use Illuminate\Support\Facades\Artisan;
use Tests\CrmTestCase;

/**
 * crm:import-contacts: Sender.net CSV export → crm_contacts. Only "active" becomes subscribed; every other status is
 * imported as its suppressed status so it can never be mailed or re-added by mistake. Dry run prints counts only.
 */
class CrmImportTest extends CrmTestCase
{
    private function csv(array $rows): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Email', 'Groups', 'Phone', 'Email status', 'Sms status', 'Transactional Email Status', 'Transactional Sms Status', 'Location', 'Created', 'First name', 'Last name'], escape: '\\');
        foreach ($rows as $r) {
            fputcsv($out, [$r[0], $r[1] ?? 'Flovatar subscribers', '', $r[2] ?? 'active', '', '', '', '', $r[3] ?? '2021-12-01 10:20:30', $r[4] ?? '', $r[5] ?? ''], escape: '\\');
        }
        rewind($out);
        $path = tempnam(sys_get_temp_dir(), 'crmcsv');
        file_put_contents($path, stream_get_contents($out));

        return $path;
    }

    private function sample(): string
    {
        return $this->csv([
            ['Alice@Example.test', 'Flovatar subscribers', 'active', '2021-12-01 10:20:30', 'Alice', 'A'],
            ['bob@example.test', 'Flovatar subscribers,nft nyc', 'unsubscribed'],
            ['carol@example.test', 'Flovatar subscribers', 'bounced'],
            ['dave@example.test', 'Sportvatar subscribers', 'spam_reported'],
            ['erin@example.test', '', ''],
            ['not-an-email', 'Flovatar subscribers', 'active'],
            ['ALICE@example.test', 'nft nyc', 'active'],
        ]);
    }

    public function test_maps_sender_statuses_names_consent_and_groups(): void
    {
        $this->artisan('crm:import-contacts', ['path' => $this->sample()])->assertSuccessful();

        $alice = Contact::where('email', 'alice@example.test')->firstOrFail();
        $this->assertSame('subscribed', $alice->status);
        $this->assertSame('Alice', $alice->first_name);
        $this->assertSame('A', $alice->last_name);
        $this->assertSame('sender-2021', $alice->source);
        $this->assertSame('2021-12-01 10:20:30', $alice->consent_at->format('Y-m-d H:i:s'));
        $this->assertEqualsCanonicalizing(['Flovatar subscribers', 'nft nyc'], $alice->tags->pluck('name')->all(), 'duplicate row (case) merges groups');
        $this->assertSame(40, strlen($alice->unsubscribe_token));

        $this->assertSame('unsubscribed', Contact::where('email', 'bob@example.test')->value('status'));
        $this->assertSame('bounced', Contact::where('email', 'carol@example.test')->value('status'));
        $this->assertSame('complained', Contact::where('email', 'dave@example.test')->value('status'));
        $this->assertSame('pending', Contact::where('email', 'erin@example.test')->value('status'), 'unknown status is never mailable');
        $this->assertNull(Contact::where('email', 'not-an-email')->first());
        $this->assertSame(5, Contact::count());
        $this->assertSame(1, Contact::subscribed()->count());
        $this->assertNull(Contact::where('email', 'bob@example.test')->value('consent_at'), 'consent only for active rows');
    }

    public function test_dry_run_writes_nothing_and_prints_counts_only(): void
    {
        $path = $this->sample();
        Artisan::call('crm:import-contacts', ['path' => $path, '--dry-run' => true]);
        $out = Artisan::output();
        $this->assertSame(0, Contact::count());
        $this->assertSame(0, Tag::count());
        $this->assertStringNotContainsStringIgnoringCase('example.test', $out, 'no email address in the output');
        $this->assertMatchesRegularExpression('/subscribed\D+1\b/', $out);
        $this->assertMatchesRegularExpression('/invalid\D+1\b/', $out);
        $this->assertMatchesRegularExpression('/duplicates\D+1\b/', $out);
        $this->assertStringContainsString('DRY RUN', $out);
    }

    public function test_reimport_never_resubscribes_and_applies_new_suppressions(): void
    {
        Contact::create(['email' => 'alice@example.test', 'status' => 'unsubscribed', 'source' => 'site-form']);
        Contact::create(['email' => 'bob@example.test', 'status' => 'subscribed', 'source' => 'site-form']);
        Contact::create(['email' => 'erin@example.test', 'status' => 'pending', 'source' => 'site-form']);
        $path = $this->csv([
            ['alice@example.test', 'Flovatar subscribers', 'active'],
            ['bob@example.test', 'Flovatar subscribers', 'bounced'],
            ['erin@example.test', 'Flovatar subscribers', 'active'],
        ]);
        $this->artisan('crm:import-contacts', ['path' => $path])->assertSuccessful();
        $this->assertSame('unsubscribed', Contact::where('email', 'alice@example.test')->value('status'));
        $this->assertSame('bounced', Contact::where('email', 'bob@example.test')->value('status'));
        $this->assertSame('subscribed', Contact::where('email', 'erin@example.test')->value('status'), 'pending + consent in the source = subscribed');
        $this->assertSame('site-form', Contact::where('email', 'alice@example.test')->value('source'), 'source of existing contacts is kept');

        // idempotent
        $this->artisan('crm:import-contacts', ['path' => $path])->assertSuccessful();
        $this->assertSame(3, Contact::count());
    }

    public function test_importer_reads_a_stream_like_stdin(): void
    {
        $stream = fopen($this->sample(), 'r');
        $stats = (new ContactImporter(source: 'sender-2021', dryRun: false))->import($stream);
        $this->assertSame(['rows' => 7, 'invalid' => 1, 'duplicates' => 1, 'created' => 5, 'updated' => 0], array_intersect_key($stats, array_flip(['rows', 'invalid', 'duplicates', 'created', 'updated'])));
        $this->assertEquals(['subscribed' => 1, 'unsubscribed' => 1, 'bounced' => 1, 'complained' => 1, 'pending' => 1], $stats['status']);
    }

    public function test_database_errors_never_echo_addresses(): void
    {
        \Illuminate\Support\Facades\Schema::drop('crm_contact_tag');
        \Illuminate\Support\Facades\Schema::drop('crm_tags');
        $path = $this->sample();
        $code = Artisan::call('crm:import-contacts', ['path' => $path]);
        $this->assertSame(1, $code);
        $out = Artisan::output();
        $this->assertStringNotContainsStringIgnoringCase('example.test', $out);
        $this->assertStringContainsString('details suppressed', $out);
    }

    public function test_rejects_a_file_without_the_expected_columns(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'crmcsv');
        file_put_contents($path, "foo,bar\n1,2\n");
        $this->artisan('crm:import-contacts', ['path' => $path])->assertFailed();
        $this->assertSame(0, Contact::count());
    }
}

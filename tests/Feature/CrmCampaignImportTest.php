<?php

namespace Tests\Feature;

use App\Models\Crm\Campaign;
use App\Models\Crm\ContactList;
use Illuminate\Support\Facades\Artisan;
use Tests\CrmTestCase;

/** crm:import-campaign: JSON (file or STDIN) → DRAFT campaign; --update replaces the content of a draft with the same name. */
class CrmCampaignImportTest extends CrmTestCase
{
    private function payloadFile(array $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'crmjson');
        file_put_contents($path, json_encode($data));

        return $path;
    }

    public function test_creates_a_draft_and_reports_problems(): void
    {
        ContactList::create(['name' => 'Main audience', 'type' => 'segment', 'filters' => []]);
        $code = Artisan::call('crm:import-campaign', ['path' => $this->payloadFile([
            'name' => 'Issue 1', 'subject' => 'Hello', 'preheader' => 'Pre',
            'html' => '<html><body>Hi [[LINK]] <a href="{{unsubscribe_link}}">u</a></body></html>', 'text' => 'Hi {{unsubscribe_link}}',
            'list' => 'Main audience',
        ])]);
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $c = Campaign::where('name', 'Issue 1')->firstOrFail();
        $this->assertSame('draft', $c->status);
        $this->assertSame('Pre', $c->preheader);
        $this->assertSame(ContactList::where('name', 'Main audience')->value('id'), $c->list_id);
        $this->assertStringContainsString('draft #'.$c->id, $out);
        $this->assertStringContainsString('[[LINK]]', $out);
    }

    public function test_update_replaces_a_draft_but_never_a_started_campaign(): void
    {
        $path = $this->payloadFile(['name' => 'Issue 2', 'subject' => 'v1', 'html' => '<p>v1</p>']);
        Artisan::call('crm:import-campaign', ['path' => $path]);
        Artisan::call('crm:import-campaign', ['path' => $this->payloadFile(['name' => 'Issue 2', 'subject' => 'v2', 'html' => '<p>v2</p>']), '--update' => true]);
        $this->assertSame(1, Campaign::where('name', 'Issue 2')->count());
        $this->assertSame('v2', Campaign::where('name', 'Issue 2')->value('subject'));

        Campaign::where('name', 'Issue 2')->update(['status' => 'sending']);
        $code = Artisan::call('crm:import-campaign', ['path' => $this->payloadFile(['name' => 'Issue 2', 'subject' => 'v3', 'html' => '<p>v3</p>']), '--update' => true]);
        $this->assertSame(1, $code);
        $this->assertSame('v2', Campaign::where('name', 'Issue 2')->value('subject'));
    }

    public function test_rejects_missing_fields(): void
    {
        $this->assertSame(1, Artisan::call('crm:import-campaign', ['path' => $this->payloadFile(['name' => 'x'])]));
        $this->assertSame(0, Campaign::count());
    }
}

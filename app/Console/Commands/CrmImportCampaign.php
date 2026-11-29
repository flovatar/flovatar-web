<?php

namespace App\Console\Commands;

use App\Models\Crm\Campaign;
use App\Models\Crm\ContactList;
use App\Services\Crm\MessageBuilder;
use Illuminate\Console\Command;

/**
 * Load campaign content as a DRAFT from a JSON object (file or STDIN), e.g. streamed over ssh so private copy never
 * lands in the repo or on disk:  ssh host 'cd site && php artisan crm:import-campaign --update' < issue.json
 *
 * Fields: name, subject, html (required); preheader, text, from_name, from_address, reply_to, list (list name).
 * --update replaces the content of an existing DRAFT/SCHEDULED/PAUSED-before-start campaign with the same name.
 */
class CrmImportCampaign extends Command
{
    protected $signature = 'crm:import-campaign {path? : JSON file, or - / nothing for STDIN} {--update : replace an unsent campaign with the same name}';

    protected $description = 'Create (or update) a DRAFT email campaign from a JSON object';

    public function handle(MessageBuilder $builder): int
    {
        $path = (string) ($this->argument('path') ?? '-');
        $raw = $path === '-' ? stream_get_contents(STDIN) : @file_get_contents($path);
        $data = json_decode((string) $raw, true);
        if (! is_array($data)) {
            $this->error('input is not a JSON object');

            return self::FAILURE;
        }
        foreach (['name', 'subject', 'html'] as $f) {
            if (trim((string) ($data[$f] ?? '')) === '') {
                $this->error("missing field: {$f}");

                return self::FAILURE;
            }
        }
        $listId = null;
        if (! empty($data['list'])) {
            $listId = ContactList::where('name', $data['list'])->value('id');
            if (! $listId) {
                $this->error('unknown list: '.$data['list']);

                return self::FAILURE;
            }
        }
        $attrs = array_filter([
            'subject' => $data['subject'],
            'preheader' => $data['preheader'] ?? null,
            'html' => $data['html'],
            'text' => $data['text'] ?? null,
            'from_name' => $data['from_name'] ?? null,
            'from_address' => $data['from_address'] ?? null,
            'reply_to' => $data['reply_to'] ?? null,
            'list_id' => $listId,
        ], fn ($v) => $v !== null);

        $campaign = Campaign::where('name', $data['name'])->latest('id')->first();
        if ($campaign && $this->option('update')) {
            if ($campaign->started_at || ! $campaign->isEditable()) {
                $this->error("campaign #{$campaign->id} has already started ({$campaign->status}): not changed");

                return self::FAILURE;
            }
            $campaign->update($attrs);
            $this->line("updated draft #{$campaign->id} ({$campaign->status})");
        } else {
            $campaign = Campaign::create(['name' => $data['name'], 'status' => Campaign::DRAFT] + $attrs);
            $this->line("created draft #{$campaign->id}");
        }
        $problems = $builder->problems($campaign);
        $this->line($problems ? 'blocking before sending: '.implode(' ', $problems) : 'ready to test-send and schedule');

        return self::SUCCESS;
    }
}

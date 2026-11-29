<?php

namespace App\Services\Crm;

use App\Models\Crm\Contact;
use App\Models\Crm\Tag;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Imports a contact CSV (Sender.net export columns: Email, Groups, "Email status", Created, First name, Last name).
 *
 * Status mapping: active → subscribed (consent_at = Created), unsubscribed → unsubscribed, bounced → bounced,
 * spam_reported → complained, anything else → pending (never mailed). Groups become tags. Existing contacts are only
 * moved to a STRONGER suppression (or pending → subscribed); a suppressed contact is never resubscribed. Rows are
 * keyed by lowercase email; duplicates are merged (strongest status, union of groups).
 */
class ContactImporter
{
    public const STATUS_MAP = [
        'active' => Contact::SUBSCRIBED,
        'subscribed' => Contact::SUBSCRIBED,
        'unsubscribed' => Contact::UNSUBSCRIBED,
        'bounced' => Contact::BOUNCED,
        'spam_reported' => Contact::COMPLAINED,
        'complained' => Contact::COMPLAINED,
    ];

    public function __construct(private string $source = 'import', private bool $dryRun = true)
    {
    }

    /**
     * @param  resource  $stream
     * @return array{rows:int, invalid:int, duplicates:int, created:int, updated:int, unchanged:int, status:array<string,int>, tags:array<string,int>}
     */
    public function import($stream): array
    {
        $entries = $this->parse($stream, $stats);
        $stats += ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'status' => array_fill_keys(Contact::STATUSES, 0), 'tags' => []];

        $tagIds = [];
        foreach (array_chunk($entries, 500, true) as $chunk) {
            $existing = Contact::whereIn('email', array_keys($chunk))->get()->keyBy('email');
            $apply = function () use ($chunk, $existing, &$stats, &$tagIds) {
                foreach ($chunk as $email => $e) {
                    /** @var Contact|null $c */
                    $c = $existing[$email] ?? null;
                    $final = $c ? $this->resolve($c->status, $e['status']) : $e['status'];
                    $stats['status'][$final]++;
                    foreach ($e['groups'] as $g) {
                        $stats['tags'][$g] = ($stats['tags'][$g] ?? 0) + 1;
                    }
                    if ($this->dryRun) {
                        $stats[$c ? ($final !== $c->status ? 'updated' : 'unchanged') : 'created']++;

                        continue;
                    }
                    if (! $c) {
                        $c = Contact::create([
                            'email' => $email,
                            'first_name' => $e['first_name'],
                            'last_name' => $e['last_name'],
                            'status' => $final,
                            'source' => $this->source,
                            'consent_at' => $final === Contact::SUBSCRIBED ? $e['consent_at'] : null,
                            'unsubscribed_at' => $final === Contact::UNSUBSCRIBED ? now() : null,
                            'last_event' => 'imported',
                            'last_event_at' => now(),
                        ]);
                        $stats['created']++;
                    } else {
                        $c->first_name = $c->first_name ?: $e['first_name'];
                        $c->last_name = $c->last_name ?: $e['last_name'];
                        if ($final !== $c->status) {
                            if ($final === Contact::SUBSCRIBED) {
                                $c->consent_at ??= $e['consent_at'];
                            }
                            if ($final === Contact::UNSUBSCRIBED) {
                                $c->unsubscribed_at ??= now();
                            }
                            $c->status = $final;
                            $c->last_event = 'imported';
                            $c->last_event_at = now();
                        }
                        $dirty = $c->isDirty();
                        $c->save();
                        $stats[$dirty ? 'updated' : 'unchanged']++;
                    }
                    if ($e['groups']) {
                        $ids = array_map(fn ($g) => $tagIds[$g] ??= Tag::firstOrCreate(['name' => $g])->id, $e['groups']);
                        $c->tags()->syncWithoutDetaching($ids);
                    }
                }
            };
            $this->dryRun ? $apply() : DB::transaction($apply);
        }

        return $stats;
    }

    /** Import status wins only if it is a stronger suppression (or pending → subscribed). */
    public function resolve(string $current, string $imported): string
    {
        $rank = Contact::SUPPRESSION_RANK;

        return ($rank[$imported] ?? 0) > ($rank[$current] ?? 0) ? $imported : $current;
    }

    /** @return array<string, array{status:string, groups:list<string>, first_name:?string, last_name:?string, consent_at:?CarbonImmutable}> */
    private function parse($stream, ?array &$stats): array
    {
        $stats = ['rows' => 0, 'invalid' => 0, 'duplicates' => 0];
        $header = fgetcsv($stream, escape: '\\');
        if (! $header) {
            throw new InvalidArgumentException('empty file');
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $idx = array_flip(array_map(fn ($h) => strtolower(trim((string) $h)), $header));
        foreach (['email', 'email status'] as $required) {
            if (! isset($idx[$required])) {
                throw new InvalidArgumentException("missing column: {$required}");
            }
        }
        $col = fn (array $row, string $name) => isset($idx[$name]) ? trim((string) ($row[$idx[$name]] ?? '')) : '';

        $entries = [];
        while (($row = fgetcsv($stream, escape: '\\')) !== false) {
            if ($row === [null] || $row === []) {
                continue;
            }
            $stats['rows']++;
            $email = Contact::normalizeEmail($col($row, 'email'));
            if ($email === '' || strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $stats['invalid']++;

                continue;
            }
            $status = self::STATUS_MAP[strtolower($col($row, 'email status'))] ?? Contact::PENDING;
            $groups = array_values(array_filter(array_map('trim', explode(',', $col($row, 'groups')))));
            $consent = null;
            if ($status === Contact::SUBSCRIBED && ($created = $col($row, 'created')) !== '') {
                try {
                    $consent = CarbonImmutable::parse($created, 'UTC');
                } catch (\Throwable) {
                    $consent = null;
                }
            }
            $first = mb_substr($col($row, 'first name'), 0, 120) ?: null;
            $last = mb_substr($col($row, 'last name'), 0, 120) ?: null;
            if (isset($entries[$email])) {
                $stats['duplicates']++;
                $prev = &$entries[$email];
                $prev['status'] = $this->resolve($prev['status'], $status);
                $prev['groups'] = array_values(array_unique(array_merge($prev['groups'], $groups)));
                $prev['first_name'] ??= $first;
                $prev['last_name'] ??= $last;
                if ($consent && (! $prev['consent_at'] || $consent->lt($prev['consent_at']))) {
                    $prev['consent_at'] = $consent;
                }
                unset($prev);

                continue;
            }
            $entries[$email] = ['status' => $status, 'groups' => $groups, 'first_name' => $first, 'last_name' => $last, 'consent_at' => $consent];
        }

        return $entries;
    }
}

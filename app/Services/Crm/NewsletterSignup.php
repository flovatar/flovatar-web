<?php

namespace App\Services\Crm;

use App\Models\Crm\Contact;
use App\Models\Crm\CrmEvent;
use Illuminate\Support\Facades\Log;

/**
 * Double opt-in for the site newsletter form. New (or previously unsubscribed) addresses get a confirmation email with
 * a one-time link; only the confirmation makes them "subscribed" (consent_at = confirmation time). Subscribed,
 * bounced and complained addresses get nothing. At most one confirmation email per address per N minutes.
 */
class NewsletterSignup
{
    public function __construct(private ResendClient $client)
    {
    }

    /** @return string what happened: created|resent|throttled|already|suppressed */
    public function subscribe(string $email, ?string $source = null): string
    {
        $email = Contact::normalizeEmail($email);
        $contact = Contact::firstOrCreate(['email' => $email], [
            'status' => Contact::PENDING,
            'source' => $source ?: (string) config('crm.newsletter_source', 'site-form'),
        ]);
        $created = $contact->wasRecentlyCreated;
        if ($contact->status === Contact::SUBSCRIBED) {
            return 'already';
        }
        if (in_array($contact->status, [Contact::BOUNCED, Contact::COMPLAINED], true)) {
            return 'suppressed';
        }
        $wait = (int) config('crm.confirm_resend_minutes', 10);
        if ($contact->confirm_sent_at && $contact->confirm_sent_at->gt(now()->subMinutes($wait))) {
            return 'throttled';
        }
        $contact->forceFill(['confirm_token' => $contact->confirm_token ?: Contact::newToken(), 'confirm_sent_at' => now()])->save();
        try {
            $this->client->send($this->email($contact));
        } catch (ResendException $e) {
            Log::warning('crm: confirmation email failed: '.$e->getMessage());
            $contact->forceFill(['confirm_sent_at' => null])->save();
        }

        return $created ? 'created' : 'resent';
    }

    /** Confirm by token. Returns the contact, or null when the token is unknown. */
    public function confirm(string $token): ?Contact
    {
        $contact = Contact::where('confirm_token', $token)->first();
        if (! $contact) {
            return null;
        }
        if (in_array($contact->status, [Contact::BOUNCED, Contact::COMPLAINED], true)) {
            return $contact;
        }
        $contact->forceFill([
            'status' => Contact::SUBSCRIBED,
            'consent_at' => now(),
            'confirmed_at' => now(),
            'confirm_token' => null,
            'unsubscribed_at' => null,
            'last_event' => 'confirmed',
            'last_event_at' => now(),
        ])->save();
        CrmEvent::create(['type' => 'confirmed', 'contact_id' => $contact->id, 'occurred_at' => now()]);

        return $contact;
    }

    public function confirmUrl(Contact $contact): string
    {
        return rtrim((string) config('crm.public_url'), '/').'/api/crm/confirm/'.$contact->confirm_token;
    }

    /** @return array<string, mixed> */
    private function email(Contact $contact): array
    {
        $url = $this->confirmUrl($contact);
        $name = trim(str_replace(['"', '<', '>'], '', (string) config('crm.from_name')));
        $from = (string) config('crm.from_address');
        $site = (string) config('app.name');
        $payload = [
            'from' => $name !== '' ? "{$name} <{$from}>" : $from,
            'to' => [$contact->email],
            'subject' => (string) config('crm.confirm_subject'),
            'html' => view('crm.confirm-email', ['url' => $url, 'site' => $site])->render(),
            'text' => "Please confirm that you want to receive the {$site} newsletter:\n\n{$url}\n\nIf you did not sign up, ignore this email: you will not be added.",
            'tags' => [['name' => 'crm_site', 'value' => MessageBuilder::siteTag()], ['name' => 'crm_confirm', 'value' => '1']],
        ];
        if ($reply = config('crm.reply_to')) {
            $payload['reply_to'] = $reply;
        }

        return $payload;
    }
}

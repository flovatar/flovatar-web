<?php

namespace App\Services\Crm;

use App\Models\Crm\Campaign;
use App\Models\Crm\CampaignSend;
use App\Models\Crm\Contact;

/**
 * Builds the Resend payload of one campaign email: per-contact placeholders, hidden preheader, unsubscribe footer when
 * the HTML has no unsubscribe link, RFC 8058 one-click headers and routing tags for the webhook.
 *
 * Placeholders ({{ name }} or {{ name|fallback }}): unsubscribe_link (Sender.net compatible), unsubscribe_url,
 * first_name, last_name, name, email. Anything else stays unresolved and blocks sending (problems()).
 */
class MessageBuilder
{
    public const PLACEHOLDERS = ['unsubscribe_link', 'unsubscribe_url', 'first_name', 'last_name', 'name', 'email'];

    private const PLACEHOLDER_RE = '/\{\{\s*([A-Za-z_][A-Za-z0-9_.]*)\s*(?:\|\s*([^}]*?))?\s*\}\}/';

    private const UNSUB_RE = '/\{\{\s*unsubscribe_(link|url)\s*(\|[^}]*)?\}\}/';

    /** @return array<string, mixed> */
    public function build(Campaign $campaign, Contact $contact, ?CampaignSend $send = null, bool $test = false): array
    {
        $unsubscribe = $test ? rtrim((string) config('crm.public_url'), '/').'/api/crm/unsubscribe/'.\App\Http\Controllers\Crm\UnsubscribeController::TEST_TOKEN : $contact->unsubscribeUrl($campaign->id);
        $values = [
            'unsubscribe_link' => $unsubscribe,
            'unsubscribe_url' => $unsubscribe,
            'first_name' => (string) $contact->first_name,
            'last_name' => (string) $contact->last_name,
            'name' => $contact->displayName(),
            'email' => $contact->email,
        ];
        $subject = trim(preg_replace('/\s+/', ' ', $this->fill((string) $campaign->subject, $values, false)));
        $payload = [
            'from' => $campaign->fromHeader(),
            'to' => [$contact->email],
            'subject' => $test ? '[TEST] '.$subject : $subject,
            'html' => $this->fill($this->html($campaign), $values, true),
        ];
        $text = $this->text($campaign);
        if ($text !== '') {
            $payload['text'] = $this->fill($text, $values, false);
        }
        if ($reply = $campaign->replyTo()) {
            $payload['reply_to'] = $reply;
        }
        // Resend rejects an empty tag value (422): an unsaved campaign (one-off test send) has no id → no campaign tag
        $tags = [];
        if ((string) $campaign->id !== '') {
            $tags[] = ['name' => 'crm_campaign', 'value' => (string) $campaign->id];
        }
        $tags[] = ['name' => 'crm_site', 'value' => self::siteTag()];
        if (! $test) {
            $list = '<'.$unsubscribe.'>';
            if ($mailto = config('crm.unsubscribe_mailto')) {
                $list .= ', <mailto:'.$mailto.'?subject=unsubscribe>';
            }
            $payload['headers'] = ['List-Unsubscribe' => $list, 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
            if ($send) {
                $tags[] = ['name' => 'crm_send', 'value' => (string) $send->id];
            }
        } else {
            $tags[] = ['name' => 'crm_test', 'value' => '1'];
        }
        $payload['tags'] = $tags;

        return $payload;
    }

    /** Short tag that tells this site's emails apart from other environments sharing the Resend account. */
    public static function siteTag(): string
    {
        return substr(sha1((string) config('app.url')), 0, 12);
    }

    /**
     * Blocking issues before a campaign may be scheduled or sent.
     *
     * @return list<string>
     */
    public function problems(Campaign $campaign): array
    {
        $p = [];
        if (trim((string) $campaign->subject) === '') {
            $p[] = 'Subject is empty.';
        }
        if (trim((string) $campaign->html) === '') {
            $p[] = 'HTML body is empty.';
        }
        $from = $campaign->from_address ?: (string) config('crm.from_address');
        if (! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $p[] = 'From address is not a valid email address.';
        }
        if (($reply = $campaign->replyTo()) && ! filter_var($reply, FILTER_VALIDATE_EMAIL)) {
            $p[] = 'Reply-to is not a valid email address.';
        }
        $all = implode("\n", [(string) $campaign->subject, (string) $campaign->preheader, (string) $campaign->html, (string) $campaign->text]);
        if (preg_match_all('/\[\[[^\]]{0,200}\]\]/', $all, $m)) {
            $p[] = 'Unfinished copy markers: '.implode(', ', array_slice(array_unique($m[0]), 0, 5));
        }
        if (preg_match_all(self::PLACEHOLDER_RE, $all, $m)) {
            $unknown = array_unique(array_diff($m[1], self::PLACEHOLDERS));
            if ($unknown) {
                $p[] = 'Unknown placeholders: '.implode(', ', array_map(fn ($x) => '{{ '.$x.' }}', array_slice($unknown, 0, 5)));
            }
        }
        if (! app(ResendClient::class)->configured()) {
            $p[] = 'Resend API key is not configured (RESEND_API_KEY or the Resend SMTP password).';
        }

        return $p;
    }

    private function html(Campaign $campaign): string
    {
        $html = (string) $campaign->html;
        $pre = trim((string) $campaign->preheader);
        if ($pre !== '' && ! str_contains(html_entity_decode(strip_tags($html)), $pre)) {
            $div = '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">'
                .e($pre).str_repeat('&#8199;&#65279;&#847;', 30).'</div>';
            $html = preg_match('/<body[^>]*>/i', $html) ? preg_replace('/(<body[^>]*>)/i', '$1'.$div, $html, 1) : $div.$html;
        }
        if (! preg_match(self::UNSUB_RE, $html)) {
            $footer = '<p style="margin:24px 0;font-family:Arial,sans-serif;font-size:12px;line-height:18px;color:#888888;text-align:center;">'
                .'You receive this email because you subscribed to the '.e(config('app.name')).' newsletter. '
                .'<a href="{{unsubscribe_link}}" style="color:#888888;text-decoration:underline;">Unsubscribe</a></p>';
            $html = preg_match('/<\/body>/i', $html) ? preg_replace('/(<\/body>)/i', $footer.'$1', $html, 1) : $html.$footer;
        }

        return $html;
    }

    private function text(Campaign $campaign): string
    {
        $text = trim((string) $campaign->text);
        if ($text !== '' && ! preg_match(self::UNSUB_RE, $text)) {
            $text .= "\n\nUnsubscribe: {{unsubscribe_link}}";
        }

        return $text;
    }

    private function fill(string $source, array $values, bool $html): string
    {
        return preg_replace_callback(self::PLACEHOLDER_RE, function ($m) use ($values, $html) {
            $key = $m[1];
            if (! array_key_exists($key, $values)) {
                return $m[0]; // unknown: left as is (problems() blocks sending)
            }
            $value = $values[$key] !== '' ? $values[$key] : trim((string) ($m[2] ?? ''));

            return $html ? e($value) : $value;
        }, $source);
    }
}

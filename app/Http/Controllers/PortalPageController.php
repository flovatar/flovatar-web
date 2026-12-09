<?php

namespace App\Http\Controllers;

use App\Models\Crm\Contact;
use App\Models\Crm\ContactList;
use App\Models\Crm\Tag;
use App\Services\Crm\NewsletterSignup;
use App\Support\PortalPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * flovatar.com/portal (PORTAL_PAGE_MODE, App\Support\PortalPage, docs/PORTAL-PAGE.md).
 *
 *  GET  /portal          the page: tease | announced | live | paused; 404 while off (and on the Solana host)
 *  POST /portal/notify   "Get notified" (tease, announced, paused): {email, consent, hp} → CRM double opt-in (NewsletterSignup) +
 *                        static list `portal-notify` + tag `portal`; source `portal-<mode>` for new contacts. JSON answer
 *                        {ok, state: done|already} or 422 {error: invalid|consent} / 429 {error: busy}. Never says more
 *                        than "already on the list".
 */
class PortalPageController extends Controller
{
    public function show(Request $request)
    {
        $mode = PortalPage::mode($request);
        if ($mode === 'off' && ($to = PortalPage::redirect($request)) !== '') {
            return redirect()->away($to, 302);
        }
        abort_if($mode === 'off', 404);

        $response = response()->view('portal-page', [
            'mode' => $mode,
            'crossingUrl' => PortalPage::crossingUrl(),
            'testRunUrl' => PortalPage::testRunUrl(),
            'cardFunding' => (bool) config('portal_page.card_funding', false),
            'opensWhen' => PortalPage::opensWhen(),
            'ogImage' => self::ogImage($mode),
            // campaign reveals (PORTAL_PAGE_REVEAL_*_AT): FUB from S12, Desiglicious from S13; unset = not named
            'reveal' => [
                'fub' => PortalPage::revealed('fub', $mode, $request),
                'desiglicious' => PortalPage::revealed('desiglicious', $mode, $request),
            ],
        ]);
        if (PortalPage::sawStealth($request)) {
            $response->header('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    /** og:image per mode: announced → PORTAL_PAGE_OG_ANNOUNCED, else the tease still; tease → tease; live/paused → live. */
    private static function ogImage(string $mode): string
    {
        return match ($mode) {
            'tease' => (string) config('portal_page.og_tease', ''),
            'announced' => (string) (config('portal_page.og_announced') ?: config('portal_page.og_tease', '')),
            default => (string) config('portal_page.og_live', ''),
        };
    }

    public function notify(Request $request, NewsletterSignup $signup): JsonResponse
    {
        abort_unless(PortalPage::acceptsNotify($request), 404);

        // honeypot: bots fill every field. Answer like a success, store nothing.
        if (trim((string) $request->input('hp', '')) !== '') {
            return $this->answer('done');
        }

        $ip = (string) $request->ip();
        $limits = (array) config('portal_page.limits', []);
        $perMinute = 'portal-notify:m:'.$ip;
        $perHour = 'portal-notify:h:'.$ip;
        if (RateLimiter::tooManyAttempts($perMinute, (int) ($limits['per_minute'] ?? 5))
            || RateLimiter::tooManyAttempts($perHour, (int) ($limits['per_hour'] ?? 30))) {
            return response()->json(['ok' => false, 'error' => 'busy'], 429)->header('Cache-Control', 'private, no-store');
        }
        RateLimiter::hit($perMinute, 60);
        RateLimiter::hit($perHour, 3600);

        $v = Validator::make($request->all(), [
            'email' => 'required|string|email:rfc,filter|max:255',
            'consent' => 'accepted',
        ]);
        if ($v->fails()) {
            $error = $v->errors()->has('email') ? 'invalid' : 'consent';

            return response()->json(['ok' => false, 'error' => $error], 422)->header('Cache-Control', 'private, no-store');
        }

        $email = Contact::normalizeEmail((string) $request->input('email'));
        // one real attempt per address per hour; repeats get the same answer and do nothing (no mail bombing)
        $perEmail = 'portal-notify:e:'.sha1($email);
        if (RateLimiter::tooManyAttempts($perEmail, (int) ($limits['per_email_hour'] ?? 1))) {
            $known = Contact::where('email', $email)->value('status') === Contact::SUBSCRIBED;

            return $this->answer($known ? 'already' : 'done');
        }
        RateLimiter::hit($perEmail, 3600);

        try {
            $result = $signup->subscribe($email, 'portal-'.PortalPage::mode($request));
            $contact = Contact::where('email', $email)->first();
            if ($contact && ! in_array($contact->status, [Contact::BOUNCED, Contact::COMPLAINED], true)) {
                $this->addToPortalList($contact);
            }
        } catch (Throwable $e) {
            Log::warning('portal notify failed: '.$e->getMessage());

            return response()->json(['ok' => false, 'error' => 'busy'], 503)->header('Cache-Control', 'private, no-store');
        }

        return $this->answer($result === 'already' ? 'already' : 'done');
    }

    private function addToPortalList(Contact $contact): void
    {
        $list = ContactList::firstOrCreate(
            ['name' => (string) config('portal_page.crm_list', 'portal-notify')],
            ['type' => ContactList::STATIC, 'description' => 'flovatar.com/portal "Get notified" form (double opt-in; only confirmed contacts are ever mailed).'],
        );
        $tag = Tag::firstOrCreate(['name' => (string) config('portal_page.crm_tag', 'portal')]);
        $contact->lists()->syncWithoutDetaching([$list->id]);
        $contact->tags()->syncWithoutDetaching([$tag->id]);
        $meta = (array) ($contact->meta ?? []);
        $meta['portal_consent_at'] ??= now()->toIso8601String();
        $contact->forceFill(['meta' => $meta])->save();
    }

    private function answer(string $state): JsonResponse
    {
        return response()->json(['ok' => true, 'state' => $state])->header('Cache-Control', 'private, no-store');
    }
}

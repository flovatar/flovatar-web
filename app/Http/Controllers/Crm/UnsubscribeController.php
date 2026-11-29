<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Crm\Contact;
use App\Models\Crm\CrmEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Public unsubscribe (api group: no session, no CSRF). GET shows a confirm button (mail scanners prefetch links and
 * must not unsubscribe anyone); POST unsubscribes — it is also the RFC 8058 one-click target that mailbox providers
 * call with "List-Unsubscribe=One-Click". Idempotent; never weakens a stronger suppression.
 */
class UnsubscribeController extends Controller
{
    /** Token used by test sends (MessageBuilder): the link works and explains itself, nothing changes. */
    public const TEST_TOKEN = 'test-email';

    private function testPage(): Response
    {
        return $this->page('This was a test email', 'In a real send this link unsubscribes the recipient (one click on the next page).');
    }

    public function show(Request $request, string $token): Response
    {
        if ($token === self::TEST_TOKEN) {
            return $this->testPage();
        }
        $contact = $this->contact($token);
        if ($contact->status === Contact::SUBSCRIBED || $contact->status === Contact::PENDING) {
            return $this->page('Unsubscribe', 'Click the button to stop receiving our newsletter at this address.', [
                'action' => $request->getRequestUri(),
                'button' => 'Unsubscribe',
            ]);
        }

        return $this->page('You are unsubscribed', 'This address will not receive our newsletter.');
    }

    public function unsubscribe(Request $request, string $token): Response
    {
        if ($token === self::TEST_TOKEN) {
            return $this->testPage();
        }
        $contact = $this->contact($token);
        if ($contact->status === Contact::SUBSCRIBED || $contact->status === Contact::PENDING) {
            $contact->confirm_token = null;
            $contact->suppress(Contact::UNSUBSCRIBED, 'unsubscribed');
            CrmEvent::create([
                'type' => 'unsubscribed',
                'contact_id' => $contact->id,
                'data' => ['campaign_id' => $request->integer('c') ?: null, 'one_click' => $request->input('List-Unsubscribe') === 'One-Click'],
                'occurred_at' => now(),
            ]);
        }

        return $this->page('You are unsubscribed', 'Done. This address will not receive our newsletter any more.');
    }

    private function contact(string $token): Contact
    {
        abort_unless(strlen($token) >= 32 && strlen($token) <= 64, 404);

        return Contact::where('unsubscribe_token', $token)->firstOr(fn () => abort(404));
    }

    private function page(string $title, string $message, array $form = []): Response
    {
        return response()->view('crm.page', ['title' => $title, 'message' => $message] + $form)
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}

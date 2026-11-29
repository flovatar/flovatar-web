<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Crm\Contact;
use App\Services\Crm\NewsletterSignup;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Double opt-in confirmation (api group). GET = button page (mail scanners never confirm), POST = confirm. */
class ConfirmController extends Controller
{
    public function show(Request $request, string $token): Response
    {
        $this->contact($token);

        return $this->page('Confirm your subscription', 'One click and you are on the list.', [
            'action' => $request->getRequestUri(),
            'button' => 'Confirm subscription',
        ]);
    }

    public function confirm(string $token, NewsletterSignup $signup): Response
    {
        $this->contact($token);
        $contact = $signup->confirm($token);
        if ($contact->status !== Contact::SUBSCRIBED) {
            return $this->page('Not possible', 'This address cannot be subscribed.');
        }

        return $this->page('You are subscribed', 'Thank you! You are subscribed to our newsletter.');
    }

    private function contact(string $token): Contact
    {
        abort_unless(strlen($token) >= 32 && strlen($token) <= 64, 404);

        return Contact::where('confirm_token', $token)->firstOr(fn () => abort(404));
    }

    private function page(string $title, string $message, array $form = []): Response
    {
        return response()->view('crm.page', ['title' => $title, 'message' => $message] + $form)
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}

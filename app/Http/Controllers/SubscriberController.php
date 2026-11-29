<?php

namespace App\Http\Controllers;

use App\Jobs\AddMailSubscriber;
use App\Models\Subscriber;
use App\Services\Crm\NewsletterSignup;
use Illuminate\Http\Request;

/**
 * Site newsletter form. CRM_NEWSLETTER=crm: double opt-in through the email CRM (App\Services\Crm\NewsletterSignup).
 * CRM_NEWSLETTER=sender: legacy Sender.net job (fallback, removable). The answer never reveals whether the address
 * was already known.
 */
class SubscriberController extends Controller
{
    public function store(Request $request, NewsletterSignup $signup)
    {
        $validated = $request->validate([
            'email' => 'required|email:rfc,filter|max:255',
        ]);

        if (config('crm.newsletter') === 'crm') {
            $signup->subscribe($validated['email']);
        } else {
            $subscriber = Subscriber::firstOrCreate([
                'email' => $validated['email'],
            ]);
            AddMailSubscriber::dispatch($subscriber);
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
        }

        return redirect('/')->with(['subscribed' => true]);
    }
}

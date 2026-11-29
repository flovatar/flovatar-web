<?php

/*
 * Email CRM (App\Models\Crm, App\Services\Crm, Filament admin panel at /admin). Docs: docs/CRM.md.
 *
 * Sending goes through the Resend REST API. The key defaults to the SMTP password when the mailer is Resend's SMTP
 * (a sending-only key is enough). Contacts are only ever mailed while their status is "subscribed".
 */

$resendSmtp = env('MAIL_HOST') === 'smtp.resend.com';

return [
    // Panel, scheduler tick and the CRM newsletter flow. Unsubscribe links and webhooks keep working when off.
    'enabled' => (bool) env('CRM_ENABLED', false),

    // Absolute base for links in emails (unsubscribe / confirm). Must reach the origin: /api/* is proxied by the Worker.
    'public_url' => rtrim((string) env('CRM_PUBLIC_URL', env('HEADLESS_FRONTEND_URL', env('APP_URL', ''))), '/'),

    'from_address' => env('CRM_FROM_ADDRESS', env('MAIL_FROM_ADDRESS', 'info@flovatar.com')),
    'from_name' => env('CRM_FROM_NAME', env('MAIL_FROM_NAME', 'Flovatar')),
    'reply_to' => env('CRM_REPLY_TO', env('CRM_FROM_ADDRESS', env('MAIL_FROM_ADDRESS'))),
    // RFC 2369 mailto alternative in List-Unsubscribe (optional)
    'unsubscribe_mailto' => env('CRM_UNSUBSCRIBE_MAILTO'),

    'resend' => [
        'key' => env('RESEND_API_KEY') ?: ($resendSmtp ? env('MAIL_PASSWORD') : null),
        'base_url' => env('RESEND_API_URL', 'https://api.resend.com'),
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
        'timeout' => (int) env('RESEND_TIMEOUT', 20),
        'batch_size' => 100, // provider maximum per batch call
    ],

    'queue' => env('CRM_QUEUE', 'default'),

    // Send pacing per campaign (campaigns can override): 600/h = a 6,000-contact list over ~10 h (domain warm-up).
    'rate_per_hour' => (int) env('CRM_RATE_PER_HOUR', 600),

    // Safety breaker: after min_sends accepted emails, a campaign pauses itself when bounces or complaints exceed these.
    'breaker' => [
        'min_sends' => (int) env('CRM_BREAKER_MIN_SENDS', 100),
        'bounce_rate' => (float) env('CRM_BREAKER_BOUNCE_RATE', 0.04),
        'complaint_rate' => (float) env('CRM_BREAKER_COMPLAINT_RATE', 0.001),
    ],

    // Site newsletter form: 'crm' (double opt-in via the CRM) or 'sender' (legacy Sender.net job).
    'newsletter' => env('CRM_NEWSLETTER', env('CRM_ENABLED', false) ? 'crm' : 'sender'),
    'newsletter_source' => env('CRM_NEWSLETTER_SOURCE', 'site-form'),
    'confirm_subject' => env('CRM_CONFIRM_SUBJECT', 'Please confirm your subscription'),
    'confirm_resend_minutes' => (int) env('CRM_CONFIRM_RESEND_MINUTES', 10),
];

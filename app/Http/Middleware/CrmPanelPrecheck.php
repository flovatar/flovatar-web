<?php

namespace App\Http\Middleware;

use App\Support\PublicCache;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware of the admin panel, before the session starts: requests without a session cookie (anonymous
 * visitors, crawlers) or a disabled CRM get a plain 404 with no Set-Cookie, exactly like a path that doesn't exist.
 * EnsureCrmAdmin then checks the admin wallet session for everyone else.
 */
class CrmPanelPrecheck
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('crm.enabled') || ! PublicCache::hasSessionCookie($request)) {
            abort(404);
        }

        return $next($request);
    }
}

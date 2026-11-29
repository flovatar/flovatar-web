<?php

namespace App\Providers\Filament;

use App\Http\Middleware\CrmPanelPrecheck;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\EnsureCrmAdmin;
use App\Http\Middleware\StartSession;
use App\Http\Middleware\VerifyCsrfToken;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\RequireLivewireHeaders;

/**
 * Admin panel (/admin): email CRM (contacts, lists, campaigns). No Filament login: access comes from the site's admin
 * wallet session (EnsureCrmAdmin + User::canAccessPanel); everyone else gets a 404. The Worker proxies /admin and
 * Livewire requests to the origin, so it works on the headless site without Worker changes.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName(config('app.name').' admin')
            ->colors(['primary' => Color::Violet])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([Dashboard::class])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                CrmPanelPrecheck::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // EnsureCrmAdmin replaces Filament's Authenticate (whose middleware priority would run it first and redirect
            // guests to a login page): it requires the admin wallet session and 404s everyone else.
            ->authMiddleware([
                EnsureCrmAdmin::class,
            ], isPersistent: true);
    }

    public function boot(): void
    {
        // Livewire is only used by this panel: its update endpoint gets the panel gate too. Without a session cookie
        // (anonymous, crawlers) or CRM disabled -> plain 404 before the session starts (no Set-Cookie; Livewire's
        // default route would answer 419 and start a session), and only admin wallet sessions get past the session.
        Livewire::setUpdateRoute(fn ($handle, $path) => Route::post($path, $handle)
            ->middleware([CrmPanelPrecheck::class, 'web', RequireLivewireHeaders::class, EnsureCrmAdmin::class])
            ->name('crm.livewire.update'));
    }
}

<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * routes/web.php reads config when it is loaded (host-bound Solana routes such as /get-started, feature flags):
     * load it again after a test changed that config at runtime.
     */
    protected function reloadWebRoutes(): void
    {
        Route::setRoutes(new RouteCollection());
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }
}

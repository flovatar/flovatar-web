<?php

namespace App\Http\Controllers;

use App\Models\Flovatar;
use App\Models\FlovatarComponent;
use App\Models\FlovatarTemplate;
use App\Models\Pack;
use Illuminate\Http\Request;
use Cache;

class FubController extends Controller
{
    public function __invoke()
    {
        // The 2022 pre-alpha builder is retired (Luca 2026-12-01): hidden until the FUB v1 page is public.
        abort(404);
    }
}

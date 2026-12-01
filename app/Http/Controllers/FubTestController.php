<?php

namespace App\Http\Controllers;

use App\Models\Flovatar;
use App\Models\FlovatarComponent;
use App\Models\FlovatarTemplate;
use App\Models\Pack;
use Illuminate\Http\Request;
use Cache;

class FubTestController extends Controller
{
    public function __invoke()
    {
        // The 2022 wizard mock is retired (Luca 2026-12-01).
        abort(404);
    }
}

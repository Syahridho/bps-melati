<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Concerns\RendersRolePage;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    use RendersRolePage;

    public function show(): Response
    {
        return Inertia::render('settings/profile/index');
    }
}

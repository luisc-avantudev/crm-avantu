<?php

use App\Domain\Repurchase\Http\Controllers\RepurchaseLinkRedirectController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'name' => config('app.name'),
    'status' => 'ok',
]));

// Repurchase short links sent in reminders: count the click and open the store cart.
Route::get('r/{tenantSlug}/{token}', RepurchaseLinkRedirectController::class)
    ->where(['tenantSlug' => '[a-z0-9-]+', 'token' => '[A-Za-z0-9]{24}'])
    ->middleware('throttle:repurchase-links')
    ->name('repurchase-links.open');

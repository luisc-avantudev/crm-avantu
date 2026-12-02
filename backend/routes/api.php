<?php

use App\Domain\Admin\Http\Controllers\PlanController;
use App\Domain\Admin\Http\Controllers\TenantAdminController;
use App\Domain\Admin\Http\Middleware\EnsureSuperadmin;
use App\Domain\Audit\Http\Controllers\AuditLogController;
use App\Domain\Identity\Http\Controllers\AuthController;
use App\Domain\Identity\Http\Controllers\MeController;
use App\Domain\Identity\Http\Controllers\RoleController;
use App\Domain\Identity\Http\Controllers\TenantUserController;
use App\Domain\Identity\Http\Controllers\TwoFactorController;
use App\Domain\Tenancy\Http\Controllers\CurrentTenantController;
use App\Domain\Tenancy\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Route;

/*
| Public: authentication.
*/
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('two-factor-challenge', [AuthController::class, 'twoFactorChallenge'])->middleware('throttle:two-factor');
});

Route::middleware('auth:sanctum')->group(function () {
    /*
    | Signed-in user (no tenant needed).
    */
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('me', [MeController::class, 'show']);
    Route::post('me/two-factor', [TwoFactorController::class, 'store']);
    Route::post('me/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:two-factor');
    Route::post('me/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes']);
    // POST, not DELETE: the password goes in the body, never in the URL.
    Route::post('me/two-factor/disable', [TwoFactorController::class, 'destroy']);

    /*
    | Tenant API: the X-Tenant header selects the tenant (README section 6).
    */
    Route::middleware([ResolveTenant::class, 'throttle:tenant'])->group(function () {
        Route::get('tenant', [CurrentTenantController::class, 'show']);
        Route::patch('tenant', [CurrentTenantController::class, 'update']);

        Route::get('users', [TenantUserController::class, 'index']);
        Route::post('users', [TenantUserController::class, 'store']);
        Route::patch('users/{user}', [TenantUserController::class, 'update'])->whereNumber('user');
        Route::delete('users/{user}', [TenantUserController::class, 'destroy'])->whereNumber('user');

        Route::get('roles', [RoleController::class, 'index']);
        Route::get('audit-log', [AuditLogController::class, 'index']);
    });

    /*
    | Superadmin panel (platform, no tenant context).
    */
    Route::prefix('admin')->middleware(EnsureSuperadmin::class)->group(function () {
        Route::get('plans', [PlanController::class, 'index']);
        Route::get('tenants', [TenantAdminController::class, 'index']);
        Route::post('tenants', [TenantAdminController::class, 'store']);
        Route::get('tenants/{tenant}', [TenantAdminController::class, 'show']);
        Route::patch('tenants/{tenant}', [TenantAdminController::class, 'update']);
    });
});

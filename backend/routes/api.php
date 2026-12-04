<?php

use App\Domain\Accounts\Http\Controllers\AccountActivityController;
use App\Domain\Accounts\Http\Controllers\AccountController;
use App\Domain\Accounts\Http\Controllers\AccountMergeController;
use App\Domain\Accounts\Http\Controllers\AccountOverviewController;
use App\Domain\Accounts\Http\Controllers\CommercialInboxController;
use App\Domain\Accounts\Http\Controllers\ContactController;
use App\Domain\Accounts\Http\Controllers\ContactPreferenceController;
use App\Domain\Accounts\Http\Controllers\CustomObjectTypeController;
use App\Domain\Accounts\Http\Controllers\CustomRecordController;
use App\Domain\Accounts\Http\Controllers\DataImportController;
use App\Domain\Accounts\Http\Controllers\FieldDefinitionController;
use App\Domain\Accounts\Http\Controllers\OrderController;
use App\Domain\Accounts\Http\Controllers\OrderIngestionController;
use App\Domain\Accounts\Http\Controllers\PriceListController;
use App\Domain\Accounts\Http\Controllers\ProductController;
use App\Domain\Accounts\Http\Controllers\TenantExportController;
use App\Domain\Admin\Http\Controllers\PlanController;
use App\Domain\Admin\Http\Controllers\TenantAdminController;
use App\Domain\Admin\Http\Middleware\EnsureSuperadmin;
use App\Domain\Audit\Http\Controllers\AuditLogController;
use App\Domain\Communications\Http\Controllers\CommunicationJourneyController;
use App\Domain\Communications\Http\Controllers\CommunicationMessageController;
use App\Domain\Communications\Http\Controllers\CommunicationSettingsController;
use App\Domain\Communications\Http\Controllers\CommunicationTemplateController;
use App\Domain\Communications\Http\Controllers\CommunicationWebhookController;
use App\Domain\Identity\Http\Controllers\AuthController;
use App\Domain\Identity\Http\Controllers\MeController;
use App\Domain\Identity\Http\Controllers\RoleController;
use App\Domain\Identity\Http\Controllers\TenantUserController;
use App\Domain\Identity\Http\Controllers\TwoFactorController;
use App\Domain\Insights\Http\Controllers\InsightsController;
use App\Domain\Insights\Http\Controllers\SegmentController;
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

Route::post('webhooks/communications/{tenantSlug}', CommunicationWebhookController::class)->middleware('throttle:webhooks')->where('tenantSlug', '[a-z0-9-]+');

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

        Route::get('accounts', [AccountController::class, 'index']);
        Route::post('accounts', [AccountController::class, 'store']);
        Route::get('accounts/{account}', [AccountController::class, 'show'])->whereNumber('account');
        Route::patch('accounts/{account}', [AccountController::class, 'update'])->whereNumber('account');
        Route::delete('accounts/{account}', [AccountController::class, 'destroy'])->whereNumber('account');
        Route::get('accounts/{account}/overview', AccountOverviewController::class)->whereNumber('account');
        Route::post('accounts/{account}/merge', AccountMergeController::class)->whereNumber('account');
        Route::get('accounts/{account}/contacts', [ContactController::class, 'index'])->whereNumber('account');
        Route::post('accounts/{account}/contacts', [ContactController::class, 'store'])->whereNumber('account');
        Route::patch('accounts/{account}/contacts/{contact}', [ContactController::class, 'update'])->whereNumber('account')->whereNumber('contact');
        Route::delete('accounts/{account}/contacts/{contact}', [ContactController::class, 'destroy'])->whereNumber('account')->whereNumber('contact');
        Route::get('accounts/{account}/contacts/{contact}/preferences', [ContactPreferenceController::class, 'index'])->whereNumber('account')->whereNumber('contact');
        Route::put('accounts/{account}/contacts/{contact}/preferences', [ContactPreferenceController::class, 'update'])->whereNumber('account')->whereNumber('contact');
        Route::get('accounts/{account}/activities', [AccountActivityController::class, 'index'])->whereNumber('account');
        Route::post('accounts/{account}/activities', [AccountActivityController::class, 'store'])->whereNumber('account');
        Route::patch('accounts/{account}/activities/{activity}', [AccountActivityController::class, 'update'])->whereNumber('account')->whereNumber('activity');
        Route::get('field-definitions', [FieldDefinitionController::class, 'index']);
        Route::post('field-definitions', [FieldDefinitionController::class, 'store']);
        Route::patch('field-definitions/{field}', [FieldDefinitionController::class, 'update'])->whereNumber('field');
        Route::delete('field-definitions/{field}', [FieldDefinitionController::class, 'destroy'])->whereNumber('field');
        Route::get('custom-objects', [CustomObjectTypeController::class, 'index']);
        Route::post('custom-objects', [CustomObjectTypeController::class, 'store']);
        Route::patch('custom-objects/{object}', [CustomObjectTypeController::class, 'update'])->where('object', '[a-z][a-z0-9_-]*');
        Route::delete('custom-objects/{object}', [CustomObjectTypeController::class, 'destroy'])->where('object', '[a-z][a-z0-9_-]*');
        Route::get('custom-objects/{object}/records', [CustomRecordController::class, 'index'])->where('object', '[a-z][a-z0-9_-]*');
        Route::post('custom-objects/{object}/records', [CustomRecordController::class, 'store'])->where('object', '[a-z][a-z0-9_-]*');
        Route::patch('custom-objects/{object}/records/{record}', [CustomRecordController::class, 'update'])->where('object', '[a-z][a-z0-9_-]*')->whereNumber('record');
        Route::delete('custom-objects/{object}/records/{record}', [CustomRecordController::class, 'destroy'])->where('object', '[a-z][a-z0-9_-]*')->whereNumber('record');
        Route::get('products', [ProductController::class, 'index']);
        Route::post('products', [ProductController::class, 'store']);
        Route::patch('products/{product}', [ProductController::class, 'update'])->whereNumber('product');
        Route::delete('products/{product}', [ProductController::class, 'destroy'])->whereNumber('product');
        Route::post('integrations/products/sync', [ProductController::class, 'sync']);
        Route::get('price-lists', [PriceListController::class, 'index']);
        Route::post('price-lists', [PriceListController::class, 'store']);
        Route::patch('price-lists/{priceList}', [PriceListController::class, 'update'])->whereNumber('priceList');
        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/{order}', [OrderController::class, 'show'])->whereNumber('order');
        Route::get('commercial/inbox', [CommercialInboxController::class, 'index']);
        Route::post('commercial/inbox/generate', [CommercialInboxController::class, 'generate']);
        Route::get('commercial/inbox-settings', [CommercialInboxController::class, 'settings']);
        Route::put('commercial/inbox-settings', [CommercialInboxController::class, 'settings']);
        Route::post('commercial/activities/{activity}/outcome', [CommercialInboxController::class, 'outcome'])->whereNumber('activity');
        Route::get('communications/settings', [CommunicationSettingsController::class, 'show']);
        Route::put('communications/settings', [CommunicationSettingsController::class, 'update']);
        Route::post('communications/settings/rotate-webhook-secret', [CommunicationSettingsController::class, 'rotateWebhookSecret']);
        Route::get('communications/variables', [CommunicationTemplateController::class, 'variables']);
        Route::get('communications/templates', [CommunicationTemplateController::class, 'index']);
        Route::post('communications/templates', [CommunicationTemplateController::class, 'store']);
        Route::patch('communications/templates/{template}', [CommunicationTemplateController::class, 'update'])->whereNumber('template');
        Route::delete('communications/templates/{template}', [CommunicationTemplateController::class, 'destroy'])->whereNumber('template');
        Route::get('communications/journeys', [CommunicationJourneyController::class, 'index']);
        Route::post('communications/journeys', [CommunicationJourneyController::class, 'store']);
        Route::patch('communications/journeys/{journey}', [CommunicationJourneyController::class, 'update'])->whereNumber('journey');
        Route::delete('communications/journeys/{journey}', [CommunicationJourneyController::class, 'destroy'])->whereNumber('journey');
        Route::post('communications/journeys/{journey}/preview', [CommunicationJourneyController::class, 'preview'])->whereNumber('journey');
        Route::get('communications/messages', [CommunicationMessageController::class, 'index']);
        Route::post('communications/messages/{message}/retry', [CommunicationMessageController::class, 'retry'])->whereNumber('message');
        Route::post('communications/dispatch-due', [CommunicationMessageController::class, 'dispatchDue']);
        Route::post('integrations/orders/sync', OrderIngestionController::class);
        Route::get('insights/scores', [InsightsController::class, 'scores']);
        Route::get('insights/cycles', [InsightsController::class, 'cycles']);
        Route::get('insights/backtest', [InsightsController::class, 'backtest']);
        Route::post('insights/recalculate', [InsightsController::class, 'recalculate']);
        Route::get('insights/scoring-rules', [InsightsController::class, 'scoringRules']);
        Route::put('insights/scoring-rules', [InsightsController::class, 'scoringRules']);
        Route::get('segments', [SegmentController::class, 'index']);
        Route::get('segments/fields', [SegmentController::class, 'fields']);
        Route::post('segments', [SegmentController::class, 'store']);
        Route::patch('segments/{segment}', [SegmentController::class, 'update'])->whereNumber('segment');
        Route::delete('segments/{segment}', [SegmentController::class, 'destroy'])->whereNumber('segment');
        Route::get('segments/{segment}/members', [SegmentController::class, 'members'])->whereNumber('segment');
        Route::post('segments/{segment}/evaluate', [SegmentController::class, 'evaluate'])->whereNumber('segment');
        Route::get('imports', [DataImportController::class, 'index']);
        Route::post('imports/preview', [DataImportController::class, 'preview']);
        Route::post('imports/{import}/process', [DataImportController::class, 'process'])->whereNumber('import');
        Route::get('imports/{import}', [DataImportController::class, 'show'])->whereNumber('import');
        Route::delete('imports/{import}', [DataImportController::class, 'destroy'])->whereNumber('import');
        Route::post('exports', [TenantExportController::class, 'store']);
        Route::get('exports/{export}', [TenantExportController::class, 'show'])->whereNumber('export');
        Route::get('exports/{export}/download', [TenantExportController::class, 'download'])->whereNumber('export')->name('tenant-exports.download');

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
        Route::delete('tenants/{tenant}', [TenantAdminController::class, 'destroy']);
    });
});

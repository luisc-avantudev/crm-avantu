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
use App\Domain\Accounts\Http\Controllers\DuplicateAccountController;
use App\Domain\Accounts\Http\Controllers\FieldDefinitionController;
use App\Domain\Accounts\Http\Controllers\OrderController;
use App\Domain\Accounts\Http\Controllers\OrderIngestionController;
use App\Domain\Accounts\Http\Controllers\PriceListController;
use App\Domain\Accounts\Http\Controllers\ProductController;
use App\Domain\Accounts\Http\Controllers\TenantExportController;
use App\Domain\Admin\Http\Controllers\IndustryPackController;
use App\Domain\Admin\Http\Controllers\PlanController;
use App\Domain\Admin\Http\Controllers\TenantAdminController;
use App\Domain\Admin\Http\Controllers\TenantBillingController;
use App\Domain\Admin\Http\Controllers\TenantBridgeController;
use App\Domain\Admin\Http\Controllers\TenantDomainController;
use App\Domain\Admin\Http\Controllers\TenantWhatsAppController;
use App\Domain\Admin\Http\Controllers\UserAdminController;
use App\Domain\Admin\Http\Middleware\EnsureSuperadmin;
use App\Domain\Analytics\Http\Controllers\AnalyticsController;
use App\Domain\Audit\Http\Controllers\AuditLogController;
use App\Domain\Billing\Http\Controllers\BillingController;
use App\Domain\Billing\Http\Controllers\BillingWebhookController;
use App\Domain\Communications\Http\Controllers\AudienceController;
use App\Domain\Communications\Http\Controllers\BridgeConnectionController;
use App\Domain\Communications\Http\Controllers\BridgeConversationWebhookController;
use App\Domain\Communications\Http\Controllers\BridgeEmailProfileController;
use App\Domain\Communications\Http\Controllers\BridgeSmtpProfileController;
use App\Domain\Communications\Http\Controllers\BridgeTemplateController;
use App\Domain\Communications\Http\Controllers\BridgeWebhookController;
use App\Domain\Communications\Http\Controllers\CampaignController;
use App\Domain\Communications\Http\Controllers\CommunicationJourneyController;
use App\Domain\Communications\Http\Controllers\CommunicationMessageController;
use App\Domain\Communications\Http\Controllers\CommunicationSettingsController;
use App\Domain\Communications\Http\Controllers\CommunicationTemplateController;
use App\Domain\Communications\Http\Controllers\CommunicationWebhookController;
use App\Domain\Communications\Http\Controllers\ConversationController;
use App\Domain\Communications\Http\Controllers\EmailChannelController;
use App\Domain\Communications\Http\Controllers\EmailImageController;
use App\Domain\Communications\Http\Controllers\EmailTrackingController;
use App\Domain\Forms\Http\Controllers\DataFormController;
use App\Domain\Forms\Http\Controllers\PublicDataFormController;
use App\Domain\Identity\Http\Controllers\AuthController;
use App\Domain\Identity\Http\Controllers\MeController;
use App\Domain\Identity\Http\Controllers\PasswordController;
use App\Domain\Identity\Http\Controllers\RoleController;
use App\Domain\Identity\Http\Controllers\TenantUserController;
use App\Domain\Identity\Http\Controllers\TwoFactorController;
use App\Domain\Insights\Http\Controllers\InsightsController;
use App\Domain\Insights\Http\Controllers\SegmentController;
use App\Domain\Integrations\Http\Controllers\ApiKeyController;
use App\Domain\Integrations\Http\Controllers\ConnectorController;
use App\Domain\Integrations\Http\Controllers\InventoryController;
use App\Domain\Integrations\Http\Controllers\PublicApi\PublicAccountController;
use App\Domain\Integrations\Http\Controllers\PublicApi\PublicRepurchaseController;
use App\Domain\Integrations\Http\Controllers\PublicApi\PublicSyncController;
use App\Domain\Integrations\Http\Controllers\ReservationController;
use App\Domain\Integrations\Http\Controllers\StockAlertController;
use App\Domain\Integrations\Http\Controllers\WebhookEndpointController;
use App\Domain\Integrations\Http\Middleware\AuthenticateApiKey;
use App\Domain\Loyalty\Http\Controllers\AccountPointsController;
use App\Domain\Loyalty\Http\Controllers\EsuiteInvoiceWebhookController;
use App\Domain\Loyalty\Http\Controllers\LoyaltyController;
use App\Domain\Loyalty\Http\Controllers\LoyaltyEventController;
use App\Domain\Onboarding\Http\Controllers\OnboardingController;
use App\Domain\Repurchase\Http\Controllers\CrossSellRuleController;
use App\Domain\Repurchase\Http\Controllers\NextBestActionController;
use App\Domain\Repurchase\Http\Controllers\RepurchaseLinkController;
use App\Domain\Repurchase\Http\Controllers\RepurchaseSettingsController;
use App\Domain\Sales\Http\Controllers\AccountCreditController;
use App\Domain\Sales\Http\Controllers\LeadCaptureController;
use App\Domain\Sales\Http\Controllers\LeadController;
use App\Domain\Sales\Http\Controllers\OpportunityController;
use App\Domain\Sales\Http\Controllers\PipelineController;
use App\Domain\Sales\Http\Controllers\PublicApi\PublicLeadController;
use App\Domain\Sales\Http\Controllers\QuoteController;
use App\Domain\Sales\Http\Controllers\SalesReportController;
use App\Domain\Sales\Http\Controllers\SalesSettingsController;
use App\Domain\Tenancy\Http\Controllers\CurrentTenantController;
use App\Domain\Tenancy\Http\Controllers\TenantBrandingController;
use App\Domain\Tenancy\Http\Controllers\TenantDomainLookupController;
use App\Domain\Tenancy\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Route;

/*
| Public: authentication.
*/
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('two-factor-challenge', [AuthController::class, 'twoFactorChallenge'])->middleware('throttle:two-factor');
});

// Which company a verified own domain belongs to (the front opened on crm.empresa.com). See docs/dominio-propio.md.
Route::get('tenant-domains/{host}', TenantDomainLookupController::class)->middleware('throttle:tenant-domains')->where('host', '[A-Za-z0-9.-]{1,253}');

// The company's color and logo, for the login and the public forms. See docs/personalizacion.md.
Route::prefix('tenant-branding/{tenantSlug}')->middleware('throttle:tenant-branding')->where(['tenantSlug' => '[a-z0-9-]+'])->group(function () {
    Route::get('/', [TenantBrandingController::class, 'show']);
    Route::get('logo', [TenantBrandingController::class, 'logo']);
});

// Pictures of the emails sent through Mailrelay, asked by the recipients' mail programs. Not limited per IP:
// Gmail and others ask for everybody's from a few addresses. See docs/integrations/bridge.md.
Route::get('email-images/{tenantSlug}/{file}', EmailImageController::class)->where(['tenantSlug' => '[a-z0-9-]+', 'file' => '[0-9a-f]{64}\.(png|jpg|webp)']);

Route::post('webhooks/communications/{tenantSlug}', CommunicationWebhookController::class)->middleware('throttle:webhooks')->where('tenantSlug', '[a-z0-9-]+');

// Campaign events from Bridge (signed with X-Avantu-Signature). See docs/integrations/bridge.md.
Route::post('webhooks/bridge/{tenantSlug}', BridgeWebhookController::class)->middleware('throttle:webhooks')->where('tenantSlug', '[a-z0-9-]+');
// WhatsApp messages and delivery statuses from Bridge, when the company answers through it.
Route::post('webhooks/bridge/{tenantSlug}/messages', BridgeConversationWebhookController::class)->middleware('throttle:webhooks')->where('tenantSlug', '[a-z0-9-]+');

// Invoice events from eSuite, for the loyalty points (token per company). See docs/puntos.md.
Route::post('webhooks/esuite/{tenantSlug}', EsuiteInvoiceWebhookController::class)->middleware('throttle:webhooks')->where('tenantSlug', '[a-z0-9-]+');

// Payment confirmations from the subscription billing gateway (signed). See docs/billing.md.
Route::post('webhooks/billing', BillingWebhookController::class)->middleware('throttle:webhooks');

// Web-to-lead form of the tenant's website (token in X-Form-Token). See docs/sales.md.
Route::post('forms/leads/{tenantSlug}', LeadCaptureController::class)->middleware('throttle:lead-forms')->where('tenantSlug', '[a-z0-9-]+');

// Personal data-form links sent to customers (no login: the token identifies the account). See docs/formularios.md.
Route::prefix('forms/data/{tenantSlug}/{token}')->where(['tenantSlug' => '[a-z0-9-]+', 'token' => '[A-Za-z0-9]{1,64}'])->middleware('throttle:data-forms')->group(function () {
    Route::get('/', [PublicDataFormController::class, 'show']);
    Route::post('verify', [PublicDataFormController::class, 'verify']);
    Route::post('submit', [PublicDataFormController::class, 'submit']);
});

/*
| Public API v1: authenticated with a tenant API key (Authorization: Bearer crm_…),
| not with a user session. The key sets the tenant. See docs/integrations/public-api.md.
*/
Route::prefix('v1')->group(function () {
    Route::middleware(AuthenticateApiKey::class.':read')->group(function () {
        Route::get('accounts', [PublicAccountController::class, 'index']);
        Route::get('accounts/{account}', [PublicAccountController::class, 'show'])->whereNumber('account');
        Route::get('accounts/{account}/next-best-actions', [PublicRepurchaseController::class, 'nextBestActions'])->whereNumber('account');
        Route::get('stock-alerts', [PublicRepurchaseController::class, 'stockAlerts']);
    });
    Route::middleware(AuthenticateApiKey::class.':write')->group(function () {
        Route::post('products/sync', [PublicSyncController::class, 'products']);
        Route::post('orders/sync', [PublicSyncController::class, 'orders']);
        Route::post('inventory/sync', [PublicSyncController::class, 'inventory']);
        Route::post('accounts/{account}/repurchase-links', [PublicRepurchaseController::class, 'repurchaseLink'])->whereNumber('account');
        Route::post('leads', [PublicLeadController::class, 'store']);
    });
});

Route::middleware('auth:sanctum')->group(function () {
    /*
    | Signed-in user (no tenant needed).
    */
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('me', [MeController::class, 'show']);
    Route::put('me/password', [PasswordController::class, 'update'])->middleware('throttle:10,1');
    Route::post('me/two-factor', [TwoFactorController::class, 'store']);
    Route::post('me/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:two-factor');
    Route::post('me/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes']);
    // POST, not DELETE: the password goes in the body, never in the URL.
    Route::post('me/two-factor/disable', [TwoFactorController::class, 'destroy']);

    /*
    | Tenant API: the X-Tenant header selects the tenant (README section 6).
    */
    // Also open while the tenant is suspended: the front shows why and how to pay.
    Route::middleware([ResolveTenant::class.':'.ResolveTenant::ALLOW_SUSPENDED, 'throttle:tenant'])->group(function () {
        Route::get('tenant', [CurrentTenantController::class, 'show']);
        Route::get('billing', [BillingController::class, 'show']);
    });

    Route::middleware([ResolveTenant::class, 'throttle:tenant'])->group(function () {
        Route::patch('tenant', [CurrentTenantController::class, 'update']);
        Route::post('tenant/branding', [TenantBrandingController::class, 'update']);
        Route::put('billing', [BillingController::class, 'update']);
        Route::get('onboarding', [OnboardingController::class, 'show']);
        Route::post('onboarding/steps/{step}/skip', [OnboardingController::class, 'skip'])->where('step', '[a-z_]+');
        Route::post('onboarding/steps/{step}/confirm', [OnboardingController::class, 'confirm'])->where('step', '[a-z_]+');
        Route::post('onboarding/industry-pack', [OnboardingController::class, 'applyPack']);
        Route::post('onboarding/finish', [OnboardingController::class, 'finish']);

        Route::get('accounts', [AccountController::class, 'index']);
        Route::post('accounts', [AccountController::class, 'store']);
        Route::get('accounts/duplicates', [DuplicateAccountController::class, 'index']);
        Route::get('accounts/duplicates/check', [DuplicateAccountController::class, 'check']);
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
        Route::get('products/facets', [ProductController::class, 'facets']);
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
        Route::get('data-forms', [DataFormController::class, 'index']);
        Route::get('data-forms/options', [DataFormController::class, 'options']);
        Route::post('data-forms', [DataFormController::class, 'store']);
        Route::get('data-forms/{form}', [DataFormController::class, 'show'])->whereNumber('form');
        Route::put('data-forms/{form}', [DataFormController::class, 'update'])->whereNumber('form');
        Route::delete('data-forms/{form}', [DataFormController::class, 'destroy'])->whereNumber('form');
        Route::get('data-forms/{form}/links', [DataFormController::class, 'links'])->whereNumber('form');
        Route::post('data-forms/{form}/links', [DataFormController::class, 'issue'])->whereNumber('form')->middleware('throttle:60,1');
        Route::post('data-forms/{form}/links/{link}/revoke', [DataFormController::class, 'revoke'])->whereNumber('form')->whereNumber('link');
        Route::get('communications/settings', [CommunicationSettingsController::class, 'show']);
        Route::put('communications/settings', [CommunicationSettingsController::class, 'update']);
        Route::post('communications/settings/rotate-webhook-secret', [CommunicationSettingsController::class, 'rotateWebhookSecret']);
        // WhatsApp conversations of the company's provider. See docs/integrations/chatwoot.md.
        Route::get('conversations', [ConversationController::class, 'index'])->middleware('throttle:120,1');
        Route::post('conversations', [ConversationController::class, 'store'])->middleware('throttle:30,1');
        Route::get('conversations/performance', [ConversationController::class, 'performance'])->middleware('throttle:60,1');
        Route::get('conversations/{conversation}/messages', [ConversationController::class, 'messages'])->whereNumber('conversation')->middleware('throttle:120,1');
        Route::post('conversations/{conversation}/messages', [ConversationController::class, 'reply'])->whereNumber('conversation')->middleware('throttle:30,1');
        Route::patch('conversations/{conversation}', [ConversationController::class, 'update'])->whereNumber('conversation')->middleware('throttle:60,1');
        Route::get('conversations/{conversation}/templates', [ConversationController::class, 'templates'])->whereNumber('conversation')->middleware('throttle:60,1');
        Route::post('conversations/{conversation}/files', [ConversationController::class, 'sendFile'])->whereNumber('conversation')->middleware('throttle:30,1');
        Route::post('conversations/{conversation}/template', [ConversationController::class, 'sendTemplate'])->whereNumber('conversation')->middleware('throttle:30,1');
        Route::get('communications/bridge', [BridgeConnectionController::class, 'show']);
        Route::get('communications/bridge/numbers', [BridgeConnectionController::class, 'numbers']);
        Route::post('communications/bridge/webhook', [BridgeConnectionController::class, 'registerWebhook'])->middleware('throttle:10,1');
        Route::delete('communications/bridge/webhook', [BridgeConnectionController::class, 'removeWebhook']);
        Route::get('communications/bridge/templates', [BridgeTemplateController::class, 'index']);
        Route::post('communications/bridge/templates', [BridgeTemplateController::class, 'store']);
        Route::post('communications/bridge/templates/sample', [BridgeTemplateController::class, 'sample']);
        Route::get('communications/bridge/templates/{template}', [BridgeTemplateController::class, 'show'])->where('template', '[0-9]{1,40}');
        Route::patch('communications/bridge/templates/{template}', [BridgeTemplateController::class, 'update'])->where('template', '[0-9]{1,40}');
        Route::delete('communications/bridge/templates/{template}', [BridgeTemplateController::class, 'destroy'])->where('template', '[0-9]{1,40}');
        Route::get('communications/bridge/templates/{template}/variables', [BridgeTemplateController::class, 'variables'])->where('template', '[0-9]{1,40}');
        Route::put('communications/bridge/templates/{template}/variables', [BridgeTemplateController::class, 'saveVariables'])->where('template', '[0-9]{1,40}');
        Route::get('communications/bridge/jobs/{job}', [BridgeTemplateController::class, 'job'])->whereUuid('job');
        Route::get('communications/bridge/smtp-profiles', [BridgeSmtpProfileController::class, 'index']);
        Route::post('communications/bridge/smtp-profiles', [BridgeSmtpProfileController::class, 'store']);
        Route::patch('communications/bridge/smtp-profiles/{profile}', [BridgeSmtpProfileController::class, 'update'])->whereUuid('profile');
        Route::post('communications/bridge/smtp-profiles/{profile}/verify', [BridgeSmtpProfileController::class, 'verify'])->whereUuid('profile');
        Route::get('communications/bridge/email-channel', [EmailChannelController::class, 'show']);
        Route::put('communications/bridge/email-channel', [EmailChannelController::class, 'update']);
        Route::get('communications/bridge/email-tracking', [EmailTrackingController::class, 'show']);
        Route::patch('communications/bridge/email-tracking', [EmailTrackingController::class, 'update']);
        Route::get('communications/bridge/email-profiles', [BridgeEmailProfileController::class, 'index']);
        Route::post('communications/bridge/email-profiles', [BridgeEmailProfileController::class, 'store']);
        Route::patch('communications/bridge/email-profiles/{profile}', [BridgeEmailProfileController::class, 'update'])->whereUuid('profile');
        Route::post('communications/bridge/email-profiles/{profile}/verify', [BridgeEmailProfileController::class, 'verify'])->whereUuid('profile')->middleware('throttle:10,1');
        Route::get('communications/bridge/email-profiles/{profile}/audiences', [BridgeEmailProfileController::class, 'audiences'])->whereUuid('profile');
        Route::get('communications/campaigns', [CampaignController::class, 'index']);
        Route::post('communications/campaigns', [CampaignController::class, 'store'])->middleware('throttle:20,1');
        Route::post('communications/campaigns/email-content', [CampaignController::class, 'emailContent'])->middleware('throttle:30,1');
        Route::get('communications/campaigns/{campaign}', [CampaignController::class, 'show'])->whereNumber('campaign');
        Route::put('communications/campaigns/{campaign}', [CampaignController::class, 'update'])->whereNumber('campaign')->middleware('throttle:20,1');
        Route::get('communications/campaigns/{campaign}/preview', [CampaignController::class, 'preview'])->whereNumber('campaign');
        Route::get('communications/campaigns/{campaign}/recipients', [CampaignController::class, 'recipients'])->whereNumber('campaign');
        Route::get('communications/campaigns/{campaign}/results', [CampaignController::class, 'results'])->whereNumber('campaign');
        Route::get('communications/campaigns/{campaign}/csv', [CampaignController::class, 'csv'])->whereNumber('campaign');
        Route::post('communications/campaigns/{campaign}/send', [CampaignController::class, 'send'])->whereNumber('campaign')->middleware('throttle:10,1');
        Route::post('communications/campaigns/{campaign}/cancel', [CampaignController::class, 'cancel'])->whereNumber('campaign');
        Route::post('communications/campaigns/{campaign}/resume', [CampaignController::class, 'resume'])->whereNumber('campaign');
        Route::post('communications/campaigns/{campaign}/retry', [CampaignController::class, 'retry'])->whereNumber('campaign');
        Route::get('communications/audience/options', [AudienceController::class, 'options']);
        Route::post('communications/audience/preview', [AudienceController::class, 'preview'])->middleware('throttle:30,1');
        Route::post('communications/audience/csv', [AudienceController::class, 'csv'])->middleware('throttle:10,1');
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
        Route::post('integrations/inventory/sync', [InventoryController::class, 'sync']);
        Route::get('integrations/connector', [ConnectorController::class, 'show']);
        Route::put('integrations/connector', [ConnectorController::class, 'update']);
        Route::post('integrations/connector/test', [ConnectorController::class, 'test']);
        Route::post('integrations/esuite/sync', [ConnectorController::class, 'syncEsuite']);
        Route::get('integrations/runs', [ConnectorController::class, 'runs']);
        Route::get('api-keys', [ApiKeyController::class, 'index']);
        Route::post('api-keys', [ApiKeyController::class, 'store']);
        Route::delete('api-keys/{key}', [ApiKeyController::class, 'destroy'])->whereNumber('key');
        Route::get('webhook-endpoints', [WebhookEndpointController::class, 'index']);
        Route::post('webhook-endpoints', [WebhookEndpointController::class, 'store']);
        Route::patch('webhook-endpoints/{endpoint}', [WebhookEndpointController::class, 'update'])->whereNumber('endpoint');
        Route::delete('webhook-endpoints/{endpoint}', [WebhookEndpointController::class, 'destroy'])->whereNumber('endpoint');
        Route::post('webhook-endpoints/{endpoint}/rotate-secret', [WebhookEndpointController::class, 'rotateSecret'])->whereNumber('endpoint');
        Route::post('webhook-endpoints/{endpoint}/test', [WebhookEndpointController::class, 'test'])->whereNumber('endpoint');
        Route::get('webhook-endpoints/{endpoint}/deliveries', [WebhookEndpointController::class, 'deliveries'])->whereNumber('endpoint');
        Route::post('webhook-deliveries/{delivery}/retry', [WebhookEndpointController::class, 'retry'])->whereNumber('delivery');
        Route::get('repurchase/settings', [RepurchaseSettingsController::class, 'show']);
        Route::put('repurchase/settings', [RepurchaseSettingsController::class, 'update']);
        Route::get('stock-alerts', [StockAlertController::class, 'index']);
        Route::post('stock-alerts/refresh', [StockAlertController::class, 'refresh']);
        Route::get('cross-sell-rules', [CrossSellRuleController::class, 'index']);
        Route::post('cross-sell-rules', [CrossSellRuleController::class, 'store']);
        Route::patch('cross-sell-rules/{rule}', [CrossSellRuleController::class, 'update'])->whereNumber('rule');
        Route::delete('cross-sell-rules/{rule}', [CrossSellRuleController::class, 'destroy'])->whereNumber('rule');
        Route::get('next-best-action/rules', [NextBestActionController::class, 'rules']);
        Route::put('next-best-action/rules', [NextBestActionController::class, 'updateRules']);
        Route::get('accounts/{account}/next-best-actions', [NextBestActionController::class, 'forAccount'])->whereNumber('account');
        Route::get('accounts/{account}/repurchase-links', [RepurchaseLinkController::class, 'index'])->whereNumber('account');
        Route::post('accounts/{account}/repurchase-links', [RepurchaseLinkController::class, 'store'])->whereNumber('account');
        Route::get('accounts/{account}/reservations', [ReservationController::class, 'index'])->whereNumber('account');
        Route::post('accounts/{account}/reservations', [ReservationController::class, 'store'])->whereNumber('account');
        // Loyalty points (module `loyalty`). See docs/puntos.md.
        Route::get('accounts/{account}/points', [AccountPointsController::class, 'index'])->whereNumber('account');
        Route::post('accounts/{account}/points', [AccountPointsController::class, 'store'])->whereNumber('account');
        Route::get('loyalty/movements', [LoyaltyController::class, 'movements']);
        Route::get('loyalty/rewards', [LoyaltyController::class, 'rewards']);
        Route::post('loyalty/rewards', [LoyaltyController::class, 'storeReward']);
        Route::patch('loyalty/rewards/{reward}', [LoyaltyController::class, 'updateReward'])->whereNumber('reward');
        Route::get('loyalty/settings', [LoyaltyController::class, 'settings']);
        Route::put('loyalty/settings', [LoyaltyController::class, 'updateSettings']);
        Route::post('loyalty/settings/rotate-webhook-token', [LoyaltyController::class, 'rotateWebhookToken']);
        Route::get('loyalty/events', [LoyaltyEventController::class, 'index']);
        Route::post('loyalty/events/{event}/retry', [LoyaltyEventController::class, 'retry'])->whereNumber('event');
        Route::get('analytics/monthly', [AnalyticsController::class, 'monthly']);
        Route::get('analytics/cohorts', [AnalyticsController::class, 'cohorts']);
        Route::get('analytics/segment-transitions', [AnalyticsController::class, 'transitions']);
        Route::get('analytics/report', [AnalyticsController::class, 'report']);
        Route::get('analytics/export/{dataset}', [AnalyticsController::class, 'export'])->where('dataset', '[a-z]+');
        Route::post('analytics/refresh', [AnalyticsController::class, 'refresh']);
        Route::get('analytics/settings', [AnalyticsController::class, 'settings']);
        Route::put('analytics/settings', [AnalyticsController::class, 'updateSettings']);
        Route::get('sales/settings', [SalesSettingsController::class, 'show']);
        Route::put('sales/settings', [SalesSettingsController::class, 'update']);
        Route::post('sales/settings/rotate-form-token', [SalesSettingsController::class, 'rotateFormToken']);
        Route::get('sales/pipelines', [PipelineController::class, 'index']);
        Route::post('sales/pipelines', [PipelineController::class, 'store']);
        Route::patch('sales/pipelines/{pipeline}', [PipelineController::class, 'update'])->whereNumber('pipeline');
        Route::delete('sales/pipelines/{pipeline}', [PipelineController::class, 'destroy'])->whereNumber('pipeline');
        Route::get('sales/leads', [LeadController::class, 'index']);
        Route::post('sales/leads', [LeadController::class, 'store']);
        Route::post('sales/leads/import', [LeadController::class, 'import']);
        Route::patch('sales/leads/{lead}', [LeadController::class, 'update'])->whereNumber('lead');
        Route::delete('sales/leads/{lead}', [LeadController::class, 'destroy'])->whereNumber('lead');
        Route::post('sales/leads/{lead}/convert', [LeadController::class, 'convert'])->whereNumber('lead');
        Route::get('sales/opportunities', [OpportunityController::class, 'index']);
        Route::post('sales/opportunities', [OpportunityController::class, 'store']);
        Route::post('sales/opportunities/generate', [OpportunityController::class, 'generate']);
        Route::get('sales/opportunities/{opportunity}', [OpportunityController::class, 'show'])->whereNumber('opportunity');
        Route::patch('sales/opportunities/{opportunity}', [OpportunityController::class, 'update'])->whereNumber('opportunity');
        Route::post('sales/opportunities/{opportunity}/move', [OpportunityController::class, 'move'])->whereNumber('opportunity');
        Route::delete('sales/opportunities/{opportunity}', [OpportunityController::class, 'destroy'])->whereNumber('opportunity');
        Route::get('sales/quotes', [QuoteController::class, 'index']);
        Route::post('sales/quotes', [QuoteController::class, 'store']);
        Route::get('sales/quotes/{quote}', [QuoteController::class, 'show'])->whereNumber('quote');
        Route::patch('sales/quotes/{quote}', [QuoteController::class, 'update'])->whereNumber('quote');
        Route::delete('sales/quotes/{quote}', [QuoteController::class, 'destroy'])->whereNumber('quote');
        Route::get('sales/quotes/{quote}/pdf', [QuoteController::class, 'pdf'])->whereNumber('quote');
        Route::post('sales/quotes/{quote}/send', [QuoteController::class, 'send'])->whereNumber('quote');
        Route::post('sales/quotes/{quote}/accept', [QuoteController::class, 'accept'])->whereNumber('quote');
        Route::post('sales/quotes/{quote}/reject', [QuoteController::class, 'reject'])->whereNumber('quote');
        Route::post('sales/quotes/{quote}/duplicate', [QuoteController::class, 'duplicate'])->whereNumber('quote');
        Route::get('sales/reports', SalesReportController::class);
        Route::get('accounts/{account}/credit', AccountCreditController::class)->whereNumber('account');
        Route::get('insights/scores', [InsightsController::class, 'scores']);
        Route::get('insights/cycles', [InsightsController::class, 'cycles']);
        Route::get('insights/backtest', [InsightsController::class, 'backtest']);
        Route::post('insights/recalculate', [InsightsController::class, 'recalculate']);
        Route::get('insights/cycle-settings', [InsightsController::class, 'cycleSettings']);
        Route::put('insights/cycle-settings', [InsightsController::class, 'updateCycleSettings']);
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
        Route::get('users', [UserAdminController::class, 'index']);
        Route::patch('users/{user}', [UserAdminController::class, 'update'])->whereNumber('user');
        Route::post('tenants', [TenantAdminController::class, 'store']);
        Route::get('tenants/{tenant}', [TenantAdminController::class, 'show']);
        Route::patch('tenants/{tenant}', [TenantAdminController::class, 'update']);
        Route::delete('tenants/{tenant}', [TenantAdminController::class, 'destroy']);
        Route::get('industry-packs', [IndustryPackController::class, 'index']);
        Route::post('tenants/{tenant}/industry-pack', [IndustryPackController::class, 'apply']);
        Route::get('tenants/{tenant}/bridge', [TenantBridgeController::class, 'show']);
        Route::put('tenants/{tenant}/bridge', [TenantBridgeController::class, 'update']);
        Route::delete('tenants/{tenant}/bridge', [TenantBridgeController::class, 'destroy']);
        Route::get('tenants/{tenant}/whatsapp', [TenantWhatsAppController::class, 'show']);
        Route::post('tenants/{tenant}/whatsapp/inboxes', [TenantWhatsAppController::class, 'inboxes'])->middleware('throttle:20,1');
        Route::get('tenants/{tenant}/whatsapp/lines', [TenantWhatsAppController::class, 'lines'])->middleware('throttle:20,1');
        Route::put('tenants/{tenant}/whatsapp', [TenantWhatsAppController::class, 'update'])->middleware('throttle:20,1');
        Route::delete('tenants/{tenant}/whatsapp', [TenantWhatsAppController::class, 'destroy']);
        Route::get('tenants/{tenant}/domain', [TenantDomainController::class, 'show']);
        Route::put('tenants/{tenant}/domain', [TenantDomainController::class, 'update']);
        Route::post('tenants/{tenant}/domain/verify', [TenantDomainController::class, 'verify']);
        Route::delete('tenants/{tenant}/domain', [TenantDomainController::class, 'destroy']);
        Route::get('tenants/{tenant}/billing', [TenantBillingController::class, 'show']);
        Route::patch('tenants/{tenant}/billing', [TenantBillingController::class, 'update']);
        Route::post('tenants/{tenant}/invoices/{invoice}/pay', [TenantBillingController::class, 'pay'])->whereNumber('invoice');
        Route::post('tenants/{tenant}/invoices/{invoice}/void', [TenantBillingController::class, 'void'])->whereNumber('invoice');
        Route::post('billing/run', [TenantBillingController::class, 'run']);
    });
});

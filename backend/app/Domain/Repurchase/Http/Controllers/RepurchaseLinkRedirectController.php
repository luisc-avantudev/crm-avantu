<?php

namespace App\Domain\Repurchase\Http\Controllers;

use App\Domain\Integrations\Webhooks\WebhookPublisher;
use App\Domain\Repurchase\Models\RepurchaseLink;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

/**
 * Public short link of a repurchase (/r/{tenant}/{token}): counts the click
 * and sends the customer to the store cart. An expired or unknown link goes
 * to the store's home page, if the tenant configured one.
 */
class RepurchaseLinkRedirectController extends Controller
{
    public function __invoke(string $tenantSlug, string $token, TenantContext $context, WebhookPublisher $webhooks): RedirectResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        abort_unless($tenant !== null && $tenant->isOperational(), 404);

        return $context->run($tenant, function (Tenant $tenant) use ($token, $webhooks): RedirectResponse {
            $link = RepurchaseLink::query()->where('token', $token)->first();
            if ($link === null || ($link->expires_at !== null && $link->expires_at->isPast())) {
                $home = RepurchaseSettings::of($tenant)->storeUrl;
                abort_if($home === null, 404);

                return redirect()->away($home);
            }
            $link->increment('clicks', 1, ['last_clicked_at' => now()]);
            $webhooks->publish('repurchase_link.clicked', [
                'link_id' => $link->id, 'mode' => $link->mode, 'account_id' => $link->account_id, 'contact_id' => $link->contact_id,
                'message_id' => $link->message_id, 'items' => $link->items, 'clicks' => $link->clicks,
            ]);

            return redirect()->away($link->target_url);
        });
    }
}

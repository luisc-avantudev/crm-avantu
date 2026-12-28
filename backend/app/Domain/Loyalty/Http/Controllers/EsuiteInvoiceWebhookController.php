<?php

namespace App\Domain\Loyalty\Http\Controllers;

use App\Domain\Loyalty\Actions\ProcessInvoiceEvent;
use App\Domain\Loyalty\Models\LoyaltyEvent;
use App\Domain\Loyalty\Support\LoyaltySettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Pennant\Feature;

/**
 * Invoice events from eSuite (one URL per company). The token goes in
 * X-Webhook-Token, as a Bearer token or, if eSuite only takes a URL, in ?token=.
 * The body is stored before it is read, so nothing is lost while its format is
 * unconfirmed: the answer is 202 even when the event needs review.
 *
 * @tags Puntos
 */
class EsuiteInvoiceWebhookController extends Controller
{
    private const MAX_BYTES = 512 * 1024;

    public function __invoke(Request $request, string $tenantSlug, TenantContext $context, ProcessInvoiceEvent $process): JsonResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        $expected = $tenant === null ? null : LoyaltySettings::of($tenant)->webhookToken;
        $token = $request->header('X-Webhook-Token') ?? $request->bearerToken() ?? $request->query('token');
        // The same answer for an unknown company and a wrong token.
        abort_unless($tenant !== null && $tenant->isOperational() && $expected !== null && is_string($token) && hash_equals($expected, $token), 401);

        $body = $request->getContent();
        abort_if(trim($body) === '', 422, 'El evento llegó vacío.');
        abort_if(strlen($body) > self::MAX_BYTES, 413);
        // PostgreSQL only stores valid UTF-8 text without null bytes.
        $body = str_replace("\0", '', mb_check_encoding($body, 'UTF-8') ? $body : mb_convert_encoding($body, 'UTF-8', 'Windows-1252'));

        return $context->run($tenant, function () use ($body, $process): JsonResponse {
            abort_unless(Feature::active(LoyaltySettings::MODULE), 404);
            $event = $process->handle(LoyaltyEvent::query()->create(['payload' => $body]));

            return response()->json(['message' => 'accepted', 'event_id' => $event->id, 'status' => $event->status], 202);
        });
    }
}

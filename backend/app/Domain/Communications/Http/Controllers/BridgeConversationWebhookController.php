<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeWebhook;
use App\Domain\Communications\WhatsApp\BridgeLine;
use App\Domain\Communications\WhatsApp\IngestBridgeEvent;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Pennant\Feature;

/**
 * WhatsApp messages and delivery statuses from Bridge, for companies whose
 * conversations go through it. Signed with X-Avantu-Signature.
 *
 * @tags Conversaciones
 */
class BridgeConversationWebhookController extends Controller
{
    public function __invoke(Request $request, string $tenantSlug, TenantContext $context): JsonResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->firstOrFail();
        $line = BridgeLine::of($tenant);
        abort_unless($line?->webhookSecret !== null && BridgeWebhook::verifyEvent(
            $line->webhookSecret,
            (string) $request->header('X-Avantu-Timestamp', ''),
            $request->getContent(),
            (string) $request->header('X-Avantu-Signature', ''),
        ), 401);

        $event = json_decode($request->getContent(), true);
        abort_unless(is_array($event), 422);

        return $context->run($tenant, function () use ($line, $event): JsonResponse {
            abort_unless(Feature::active('b2c'), 404);

            return response()->json(['message' => 'accepted', 'applied' => (new IngestBridgeEvent($line))->handle($event)]);
        });
    }
}

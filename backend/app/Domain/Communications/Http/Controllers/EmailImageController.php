<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Campaigns\HostedImages;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A picture of an email sent through Mailrelay. Public, because the recipients'
 * mail programs ask for it; its name is the hash of its content, so it never changes.
 *
 * @tags Comunicaciones
 */
class EmailImageController extends Controller
{
    /** @unauthenticated */
    public function __invoke(TenantContext $context, string $tenantSlug, string $file): StreamedResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        abort_if($tenant === null, 404);

        return $context->run($tenant, function () use ($file): StreamedResponse {
            $disk = Storage::disk('tenant');
            abort_unless($disk->exists(HostedImages::path($file)), 404);

            return $disk->response(HostedImages::path($file), headers: [
                'Cache-Control' => 'public, max-age=31536000, immutable',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'",
            ]);
        });
    }
}

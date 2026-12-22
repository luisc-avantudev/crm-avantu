<?php

namespace App\Domain\Tenancy\Http\Controllers;

use App\Domain\Tenancy\Actions\UpdateTenantBranding;
use App\Domain\Tenancy\Http\Requests\UpdateTenantBrandingRequest;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The company's look: main color and logo. Reading is public, because the
 * login and the public forms show it before anyone signs in. See docs/personalizacion.md.
 *
 * @tags Empresa
 */
class TenantBrandingController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * A company's color and logo (null: the product's own).
     *
     * An unknown company gets the same answer as one that changed nothing, so
     * this does not tell which companies exist.
     *
     * @unauthenticated
     */
    public function show(string $tenantSlug): JsonResponse
    {
        return $this->branding(Tenant::query()->where('slug', $tenantSlug)->first());
    }

    /**
     * The logo file.
     *
     * @unauthenticated
     */
    public function logo(string $tenantSlug): StreamedResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        abort_if($tenant === null || $tenant->brand_logo_path === null, 404);
        $path = $tenant->brand_logo_path;

        return $this->context->run($tenant, function () use ($path): StreamedResponse {
            $disk = Storage::disk('tenant');
            abort_unless($disk->exists($path), 404);

            return $disk->response($path, headers: [
                'Cache-Control' => 'public, max-age=86400',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'",
            ]);
        });
    }

    /**
     * Change the color or the logo. Only the company's owner.
     *
     * POST, not PATCH: PHP only reads uploaded files from a POST.
     */
    public function update(UpdateTenantBrandingRequest $request, UpdateTenantBranding $update): JsonResponse
    {
        $tenant = $this->context->getOrFail();
        $update->handle($tenant, $request->safe()->only('color'), $request->file('logo'), $request->boolean('remove_logo'));

        return $this->branding($tenant);
    }

    private function branding(?Tenant $tenant): JsonResponse
    {
        $logo = $tenant?->brand_logo_path;

        return response()->json(['data' => [
            /** @var string|null #rrggbb */
            'color' => $tenant?->brand_color,
            /** @var string|null Path under the API's base URL; it changes with every upload. */
            'logo_path' => $tenant === null || $logo === null ? null : "/tenant-branding/{$tenant->slug}/logo?v=".pathinfo($logo, PATHINFO_FILENAME),
        ]]);
    }
}

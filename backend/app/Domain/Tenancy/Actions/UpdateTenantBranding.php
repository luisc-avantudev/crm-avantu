<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Changes the current tenant's main color and logo. Must run inside the
 * tenant's context (the logo lives on the tenant disk).
 */
final readonly class UpdateTenantBranding
{
    /**
     * @param  array<string, mixed>  $data  `color` only when it changes (null resets it)
     */
    public function handle(Tenant $tenant, array $data, ?UploadedFile $logo = null, bool $removeLogo = false): void
    {
        $previousLogo = $tenant->brand_logo_path;

        if (array_key_exists('color', $data)) {
            $tenant->brand_color = $data['color'] === null ? null : Str::lower((string) $data['color']);
        }

        if ($logo !== null) {
            // A new name on every upload, so browsers never show the old logo from their cache.
            $path = $logo->storeAs('branding', Str::random(20).'.'.$logo->extension(), 'tenant');
            if ($path === false) {
                throw ValidationException::withMessages(['logo' => __('tenancy.brand_logo_not_saved')]);
            }
            $tenant->brand_logo_path = $path;
        } elseif ($removeLogo) {
            $tenant->brand_logo_path = null;
        }

        if (! $tenant->isDirty()) {
            return;
        }

        $changes = array_keys($tenant->getDirty());
        $tenant->save();

        if ($previousLogo !== null && $previousLogo !== $tenant->brand_logo_path) {
            Storage::disk('tenant')->delete($previousLogo);
        }

        activity('settings')
            ->performedOn($tenant)
            ->event('branding_updated')
            ->withProperties(['color' => $tenant->brand_color, 'logo_changed' => in_array('brand_logo_path', $changes, true)])
            ->log('Personalización de la empresa actualizada');
    }
}

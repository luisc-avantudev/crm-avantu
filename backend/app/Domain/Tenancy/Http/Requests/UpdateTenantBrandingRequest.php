<?php

namespace App\Domain\Tenancy\Http\Requests;

use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Only the company's owner changes how its front looks: the role itself is
 * checked, not a permission, so support access by a superadmin is left out too.
 */
class UpdateTenantBrandingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole(Permissions::ROLE_OWNER) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Main color as #rrggbb; null goes back to the product's color.
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // No SVG: it can carry scripts and the logo is served to anyone.
            'logo' => ['sometimes', 'file', 'max:1024', 'mimes:png,jpg,jpeg,webp', 'dimensions:min_width=32,min_height=32,max_width=4000,max_height=4000'],
            // Goes back to the product's logo.
            'remove_logo' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'color.regex' => __('tenancy.brand_color_invalid'),
            'logo.mimes' => __('tenancy.brand_logo_type'),
            'logo.max' => __('tenancy.brand_logo_size'),
            'logo.uploaded' => __('tenancy.brand_logo_size'),
            'logo.dimensions' => __('tenancy.brand_logo_dimensions'),
        ];
    }
}

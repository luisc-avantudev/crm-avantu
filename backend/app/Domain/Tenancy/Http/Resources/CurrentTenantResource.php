<?php

namespace App\Domain\Tenancy\Http\Resources;

use App\Domain\Billing\Models\Subscription;
use App\Domain\Communications\WhatsApp\WhatsAppSettings;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Plans;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Pennant\Feature;

/**
 * Everything the front needs to draw the tenant's shell: regional settings,
 * active modules and what the signed-in user may do.
 *
 * @mixin Tenant
 */
class CurrentTenantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();
        $modules = app(Plans::class)->modules();

        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'plan' => $this->plan,
            'status' => $this->status,
            /** ISO 4217, e.g. COP */
            'currency' => $this->currency,
            /** IANA time zone, e.g. America/Bogota */
            'timezone' => $this->timezone,
            /** BCP 47, e.g. es-CO */
            'locale' => $this->locale,
            /**
             * Active modules, plus `conversations`: whether the platform connected a WhatsApp provider.
             *
             * @var array<string, bool>
             */
            'features' => [
                ...collect($modules)->mapWithKeys(fn (string $module) => [$module => Feature::active($module)])->all(),
                'conversations' => WhatsAppSettings::providerOf($this->resource) !== null,
            ],
            /** @var list<string> */
            'permissions' => $user->is_superadmin
                ? Permissions::all()
                : $user->getAllPermissions()->pluck('name')->values()->all(),
            /** @var list<string> */
            'roles' => $user->getRoleNames()->values()->all(),
            'support_access' => ! $user->belongsToTenant($this->resource),
            'industry_pack' => $this->industry_pack,
            /**
             * Email domains the company accepts for its users (set by the platform); null means any.
             *
             * @var list<string>|null
             */
            'allowed_email_domains' => $this->allowed_email_domains,
            /** Whether the guided onboarding is still open (only shown to who can manage settings). */
            'onboarding_pending' => $this->onboarding_completed_at === null && $user->can(Permissions::SETTINGS_MANAGE),
            /**
             * Subscription state for the banners, for who can manage settings (null otherwise).
             *
             * @var array{status: string, trial_ends_at: string|null, past_due_since: string|null, suspends_on: string|null}|null
             */
            'billing' => $user->can(Permissions::SETTINGS_MANAGE) ? $this->billing() : null,
        ];
    }

    /** @return array{status: string, trial_ends_at: string|null, past_due_since: string|null, suspends_on: string|null}|null */
    private function billing(): ?array
    {
        $subscription = Subscription::query()->where('tenant_id', $this->id)->first();
        if ($subscription === null) {
            return null;
        }

        return [
            'status' => $subscription->status->value,
            'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'past_due_since' => $subscription->past_due_since?->toIso8601String(),
            'suspends_on' => $subscription->past_due_since?->copy()->addDays(max(0, (int) config('billing.grace_days', 7)))->toDateString(),
        ];
    }
}

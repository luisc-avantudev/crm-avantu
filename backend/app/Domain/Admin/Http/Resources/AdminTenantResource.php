<?php

namespace App\Domain\Admin\Http\Resources;

use App\Domain\Billing\Http\Resources\SubscriptionResource;
use App\Domain\Communications\WhatsApp\WhatsAppSettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Plans;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tenant
 */
class AdminTenantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'plan' => $this->plan,
            'status' => $this->status,
            'currency' => $this->currency,
            'timezone' => $this->timezone,
            'locale' => $this->locale,
            'limits' => $this->limits,
            'features' => $this->features,
            /**
             * Modules on, after applying plan and overrides.
             *
             * @var array<string, bool>
             */
            'modules' => collect(app(Plans::class)->modules())->mapWithKeys(fn (string $m) => [$m => $this->hasModule($m)])->all(),
            'users_count' => $this->whenCounted('users'),
            /**
             * Email domains the company accepts for its users; null means any.
             *
             * @var list<string>|null
             */
            'allowed_email_domains' => $this->allowed_email_domains,
            /**
             * Members whose email the allowed domains leave out: they can no longer enter.
             *
             * @var list<string>
             */
            'users_outside_email_domains' => $this->usersOutsideEmailDomains(),
            /** The company's own domain (e.g. crm.laholandapets.com); it serves the company only once verified. */
            'custom_domain' => $this->custom_domain,
            'custom_domain_verified' => $this->custom_domain_verified_at !== null,
            /** Service that handles the company's WhatsApp conversations (`chatwoot`), or null. */
            'whatsapp_provider' => WhatsAppSettings::providerOf($this->resource),
            'industry_pack' => $this->industry_pack,
            'pack_applied_at' => $this->pack_applied_at?->toIso8601String(),
            'trial_ends_at' => $this->trial_ends_at?->toIso8601String(),
            'onboarding_completed_at' => $this->onboarding_completed_at?->toIso8601String(),
            /** Minutes from creation to the end of onboarding (exit criterion: under 60). */
            'onboarding_minutes' => $this->onboarding_completed_at === null ? null : (int) $this->created_at->diffInMinutes($this->onboarding_completed_at),
            'subscription' => new SubscriptionResource($this->whenLoaded('subscription')),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }

    /**
     * @return list<string>
     */
    private function usersOutsideEmailDomains(): array
    {
        if (($this->allowed_email_domains ?? []) === []) {
            return [];
        }

        /** @var list<string> */
        return $this->users()->orderBy('email')->pluck('email')
            ->reject(fn (string $email): bool => $this->allowsEmail($email))
            ->values()
            ->all();
    }
}

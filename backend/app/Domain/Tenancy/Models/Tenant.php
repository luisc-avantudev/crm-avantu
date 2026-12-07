<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Billing\Models\Subscription;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Plans;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A company using the CRM. Platform table: it has no tenant_id and no RLS.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string $plan
 * @property string|null $industry_pack
 * @property Carbon|null $pack_applied_at
 * @property Carbon|null $onboarding_completed_at
 * @property TenantStatus $status
 * @property array<string, int|null>|null $limits
 * @property array<string, bool>|null $features
 * @property string $currency
 * @property string $timezone
 * @property string $locale
 * @property array<string, mixed>|null $settings
 * @property Carbon|null $trial_ends_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Subscription|null $subscription
 */
#[Fillable(['slug', 'name', 'plan', 'status', 'limits', 'features', 'currency', 'timezone', 'locale', 'settings', 'trial_ends_at', 'industry_pack', 'pack_applied_at', 'onboarding_completed_at'])]
#[Hidden(['settings'])]
#[UseFactory(TenantFactory::class)]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    /**
     * Subdomains that can never be a tenant.
     */
    public const RESERVED_SLUGS = ['www', 'api', 'app', 'admin', 'mail', 'static', 'assets'];

    public const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'active',
        'currency' => 'COP',
        'timezone' => 'America/Bogota',
        'locale' => 'es-CO',
    ];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'limits' => 'array',
            'features' => 'array',
            'settings' => 'encrypted:array',
            'trial_ends_at' => 'datetime',
            'pack_applied_at' => 'datetime',
            'onboarding_completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /**
     * @return HasOne<Subscription, $this>
     */
    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    public function isOperational(): bool
    {
        return $this->status->isOperational();
    }

    /**
     * A usage limit: the tenant's own override, else the plan's. Null means unlimited.
     */
    public function limit(string $key): ?int
    {
        if (is_array($this->limits) && array_key_exists($key, $this->limits)) {
            return $this->limits[$key] === null ? null : (int) $this->limits[$key];
        }

        return app(Plans::class)->limit($this->plan, $key);
    }

    /**
     * Whether a module is on: the tenant's override, else what its plan includes.
     */
    public function hasModule(string $module): bool
    {
        if (is_array($this->features) && array_key_exists($module, $this->features)) {
            return (bool) $this->features[$module];
        }

        return app(Plans::class)->includes($this->plan, $module);
    }
}

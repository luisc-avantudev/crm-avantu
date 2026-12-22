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
 * @property list<string>|null $allowed_email_domains
 * @property string|null $custom_domain
 * @property string|null $custom_domain_token
 * @property Carbon|null $custom_domain_verified_at
 * @property string|null $brand_color
 * @property string|null $brand_logo_path
 * @property Carbon|null $trial_ends_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Subscription|null $subscription
 */
#[Fillable(['slug', 'name', 'plan', 'status', 'limits', 'features', 'currency', 'timezone', 'locale', 'settings', 'trial_ends_at', 'industry_pack', 'pack_applied_at', 'onboarding_completed_at', 'allowed_email_domains'])]
#[Hidden(['settings', 'custom_domain_token'])]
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
            'allowed_email_domains' => 'array',
            'custom_domain_verified_at' => 'datetime',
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
        return $this->belongsToMany(User::class)->withPivot('deactivated_at')->withTimestamps();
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
     * Whether an email may belong to a user of this company: any email when
     * no domains are set, otherwise only those whose domain is one of them
     * (exact match, so sub.laholandapets.com is not laholandapets.com).
     */
    public function allowsEmail(string $email): bool
    {
        $domains = $this->allowed_email_domains ?? [];
        if ($domains === []) {
            return true;
        }

        $at = strrpos($email, '@');

        return $at !== false && in_array(strtolower(substr($email, $at + 1)), $domains, true);
    }

    /**
     * The allowed domains for messages, e.g. "@laholandapets.com o @holanda.co".
     */
    public function allowedEmailDomainsLabel(): string
    {
        $domains = array_map(fn (string $domain): string => "@{$domain}", $this->allowed_email_domains ?? []);
        $last = array_pop($domains);

        return $domains === [] ? (string) $last : implode(', ', $domains)." o {$last}";
    }

    /**
     * Cleans a list of domains typed by a person: lower case, without a
     * leading @, without blanks or repeats. An empty list becomes null (any domain).
     *
     * @param  array<int, mixed>|null  $domains
     * @return list<string>|null
     */
    public static function normalizeEmailDomains(?array $domains): ?array
    {
        $clean = array_map(fn (mixed $domain): string => ltrim(strtolower(trim(is_scalar($domain) ? (string) $domain : '')), '@'), $domains ?? []);
        $clean = array_values(array_unique(array_filter($clean, fn (string $domain): bool => $domain !== '')));

        return $clean === [] ? null : $clean;
    }

    /**
     * The company's own domain, only once DNS proved it owns it.
     */
    public function verifiedCustomDomain(): ?string
    {
        return $this->custom_domain !== null && $this->custom_domain_verified_at !== null ? $this->custom_domain : null;
    }

    /**
     * Address of the company's front: its own domain once verified, else its subdomain.
     * Links sent to customers (data forms) start here.
     */
    public function frontUrl(): string
    {
        $domain = $this->verifiedCustomDomain();
        if ($domain !== null) {
            return config('app.custom_domain_scheme', 'https').'://'.$domain;
        }

        return rtrim(str_replace('{tenant}', $this->slug, (string) config('app.tenant_front_url')), '/');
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

<?php

namespace App\Domain\Integrations\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A key for the public API (/api/v1). Only its SHA-256 hash is stored; the
 * plain key is shown once, when it is created. The table has no RLS because
 * a key is looked up before the tenant is known (see the migration).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string $prefix
 * @property string $token_hash
 * @property list<string> $abilities read | write
 * @property int|null $created_by
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 */
class ApiKey extends Model
{
    use BelongsToTenant;

    public const ABILITIES = ['read', 'write'];

    protected $fillable = ['name', 'prefix', 'token_hash', 'abilities', 'created_by', 'last_used_at', 'expires_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['abilities' => 'array', 'last_used_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return array{prefix: string, plain: string, hash: string} */
    public static function generate(): array
    {
        $prefix = Str::lower(Str::random(10));
        $plain = 'crm_'.$prefix.'_'.Str::random(40);

        return ['prefix' => $prefix, 'plain' => $plain, 'hash' => hash('sha256', $plain)];
    }

    /** The key a request presents, found without a tenant context. Revoked and expired keys are never found. */
    public static function findActive(string $plain): ?self
    {
        if (preg_match('/^crm_([a-z0-9]{10})_[A-Za-z0-9]{40}$/', $plain, $match) !== 1) {
            return null;
        }
        $key = self::query()->withoutGlobalScope('tenant')->where('prefix', $match[1])->first();

        return $key !== null && hash_equals($key->token_hash, hash('sha256', $plain)) && $key->usable() ? $key : null;
    }

    public function usable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function can(string $ability): bool
    {
        return in_array($ability, $this->abilities, true) || ($ability === 'read' && in_array('write', $this->abilities, true));
    }
}

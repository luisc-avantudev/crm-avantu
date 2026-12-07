<?php

namespace App\Domain\Sales\Http\Requests;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Validation\Rules\Exists;

/** Validation rules shared by the sales requests, scoped to the current tenant. */
final class Members
{
    public static function user(): Exists
    {
        return (new Exists('tenant_user', 'user_id'))->where('tenant_id', app(TenantContext::class)->id());
    }

    public static function of(string $table): Exists
    {
        return (new Exists($table, 'id'))->where('tenant_id', app(TenantContext::class)->id());
    }
}

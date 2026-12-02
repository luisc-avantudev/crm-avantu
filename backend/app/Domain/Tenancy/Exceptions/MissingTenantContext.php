<?php

namespace App\Domain\Tenancy\Exceptions;

use LogicException;

/**
 * Thrown when tenant-owned data is touched without a tenant context.
 *
 * Code that runs outside an HTTP request (jobs, commands, the scheduler)
 * must set the context first, e.g. with TenantContext::run().
 */
class MissingTenantContext extends LogicException
{
    public static function for(string $what): self
    {
        return new self("No tenant context is set: cannot use {$what}. Wrap the call in TenantContext::run().");
    }
}

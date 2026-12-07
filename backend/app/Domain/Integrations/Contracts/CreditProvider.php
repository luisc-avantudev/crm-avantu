<?php

namespace App\Domain\Integrations\Contracts;

use App\Domain\Integrations\Support\CreditTerms;

/** Reads an account's credit conditions (limit, available balance, payment term) from the ERP. */
interface CreditProvider
{
    public function supportsCredit(): bool;

    /** Null when the source system does not know the account. */
    public function credit(string $accountRef): ?CreditTerms;
}

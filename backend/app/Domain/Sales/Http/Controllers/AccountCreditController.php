<?php

namespace App\Domain\Sales\Http\Controllers;

use App\Domain\Accounts\Models\Account;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Sales\Http\Concerns\GuardsSales;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * An account's credit conditions read from the ERP through the connector
 * (CreditProvider), when the connector supports it. Never stored in the CRM.
 *
 * @tags Ventas B2B
 */
class AccountCreditController extends Controller
{
    use GuardsSales;

    public function __invoke(int $account, ConnectorManager $connectors): JsonResponse
    {
        $this->guard();
        $record = Account::query()->findOrFail($account);
        $provider = $connectors->credit();
        if (! $provider->supportsCredit()) {
            return response()->json(['data' => ['supported' => false, 'available' => false, 'message' => 'El conector no informa condiciones de crédito.', 'credit' => null]]);
        }
        if (blank($record->document_number)) {
            return response()->json(['data' => ['supported' => true, 'available' => false, 'message' => 'La cuenta no tiene número de documento para consultarla en el ERP.', 'credit' => null]]);
        }
        try {
            $credit = $provider->credit((string) $record->document_number);
        } catch (ConnectorUnavailable $error) {
            return response()->json(['data' => ['supported' => true, 'available' => false, 'message' => $error->getMessage(), 'credit' => null]]);
        }

        return response()->json(['data' => [
            'supported' => true,
            'available' => $credit !== null,
            'message' => $credit === null ? 'El ERP no tiene condiciones de crédito para esta cuenta.' : null,
            'credit' => $credit?->toArray(),
        ]]);
    }
}

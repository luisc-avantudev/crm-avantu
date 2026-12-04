<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Actions\MergeAccounts;
use App\Domain\Accounts\Http\Resources\AccountResource;
use App\Domain\Accounts\Models\Account;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AccountMergeController extends Controller
{
    public function __invoke(Request $request, int $account, MergeAccounts $merge): AccountResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $survivor = Account::query()->findOrFail($account);
        $data = $request->validate(['duplicate_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('tenant_id', app(TenantContext::class)->id())]]);
        $duplicate = Account::query()->whereKey($data['duplicate_account_id'])->firstOrFail();

        return new AccountResource($merge->handle($survivor, $duplicate));
    }
}

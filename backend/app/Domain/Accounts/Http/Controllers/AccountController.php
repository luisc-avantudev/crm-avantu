<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\AccountResource;
use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Support\AccountSearch;
use App\Domain\Accounts\Validation\AccountCustomFieldRules;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** @tags Cuentas */
class AccountController extends Controller
{
    public function __construct(private readonly AccountCustomFieldRules $customFieldRules) {}

    /**
     * Accounts by name, 25 per page (100 at most). `search` finds by name
     * (words in any order, accents ignored) or document number, whole or partial.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        $accounts = Account::query()
            ->when($request->string('search')->trim()->toString(), fn ($query, string $search) => AccountSearch::apply($query, $search))
            ->when($request->string('type')->toString(), fn ($query, string $type) => $query->where('type', $type))
            ->withCount('contacts')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return AccountResource::collection($accounts);
    }

    public function store(Request $request): AccountResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate([
            'type' => ['required', Rule::in(['person', 'organization'])],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'document_type' => ['nullable', 'string', 'max:30'],
            'document_number' => ['nullable', 'string', 'max:80'],
            'zone' => ['nullable', 'string', 'max:120'],
            'preferred_channel' => ['nullable', Rule::in(Account::CHANNELS)],
        ] + $this->customFieldRules->rules());

        return new AccountResource(Account::query()->create($data));
    }

    public function show(int $account): AccountResource
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return new AccountResource(Account::query()->with('contacts.communicationPreferences')->findOrFail($account));
    }

    public function update(Request $request, int $account): AccountResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = Account::query()->findOrFail($account);
        $data = $request->validate([
            'type' => ['sometimes', Rule::in(['person', 'organization'])],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'document_type' => ['sometimes', 'nullable', 'string', 'max:30'],
            'document_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'zone' => ['sometimes', 'nullable', 'string', 'max:120'],
            'preferred_channel' => ['sometimes', 'nullable', Rule::in(Account::CHANNELS)],
        ] + $this->customFieldRules->rules(updating: true));
        if (array_key_exists('custom_fields', $data)) {
            $data['custom_fields'] = array_merge($record->custom_fields ?? [], $data['custom_fields']);
        }
        $record->update($data);

        return new AccountResource($record->refresh());
    }

    public function destroy(int $account): Response
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        Account::query()->findOrFail($account)->delete();

        return response()->noContent();
    }
}

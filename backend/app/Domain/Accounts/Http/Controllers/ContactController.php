<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\ContactResource;
use App\Domain\Accounts\Models\Account;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/** @tags Contactos */
class ContactController extends Controller
{
    public function index(int $account): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $contacts = Account::query()->findOrFail($account)->contacts()->with('communicationPreferences')->orderBy('first_name')->paginate(25);

        return ContactResource::collection($contacts);
    }

    public function store(Request $request, int $account): ContactResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $parent = Account::query()->findOrFail($account);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        if (($data['is_primary'] ?? false) === true) {
            $parent->contacts()->update(['is_primary' => false]);
        }

        return new ContactResource($parent->contacts()->create($data));
    }

    public function update(Request $request, int $account, int $contact): ContactResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $parent = Account::query()->findOrFail($account);
        $record = $parent->contacts()->findOrFail($contact);
        $data = $request->validate([
            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);
        if (($data['is_primary'] ?? false) === true) {
            $parent->contacts()->where('id', '!=', $record->getKey())->update(['is_primary' => false]);
        }
        $record->update($data);

        return new ContactResource($record->refresh());
    }

    public function destroy(int $account, int $contact): Response
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        Account::query()->findOrFail($account)->contacts()->findOrFail($contact)->delete();

        return response()->noContent();
    }
}

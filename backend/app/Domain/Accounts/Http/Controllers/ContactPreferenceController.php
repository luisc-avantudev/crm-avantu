<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\ContactPreferenceResource;
use App\Domain\Accounts\Models\Account;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContactPreferenceController extends Controller
{
    public function index(int $account, int $contact): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $parent = Account::query()->findOrFail($account);
        $record = $parent->contacts()->findOrFail($contact);

        return ContactPreferenceResource::collection($record->communicationPreferences()->orderBy('channel')->get());
    }

    public function update(Request $request, int $account, int $contact): ContactPreferenceResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $parent = Account::query()->findOrFail($account);
        $record = $parent->contacts()->findOrFail($contact);
        $data = $request->validate([
            'channel' => ['required', Rule::in(['email', 'sms', 'whatsapp', 'phone'])],
            'consent_status' => ['required', Rule::in(['unknown', 'granted', 'withdrawn'])],
            'consented_at' => ['sometimes', 'nullable', 'date'],
            'consent_source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'legal_basis' => ['sometimes', 'nullable', 'string', 'max:120'],
            'preferences' => ['sometimes', 'array'],
        ]);
        $existing = $record->communicationPreferences()->where('channel', $data['channel'])->first();
        if ($data['consent_status'] === 'granted') {
            $data['consent_source'] = $data['consent_source'] ?? $existing?->consent_source;
            $data['legal_basis'] = $data['legal_basis'] ?? $existing?->legal_basis;
            if (blank($data['consent_source']) || blank($data['legal_basis'])) {
                throw ValidationException::withMessages(['consent_source' => 'Al conceder consentimiento registra la fuente y la base legal.']);
            }
            $data['consented_at'] ??= now();
        }
        $data['account_id'] = $parent->id;
        $data['is_allowed'] = $data['consent_status'] === 'granted';
        if ($data['consent_status'] === 'withdrawn') {
            $data['consented_at'] ??= now();
        }
        $preference = $record->communicationPreferences()->updateOrCreate(['channel' => $data['channel']], $data);

        return new ContactPreferenceResource($preference);
    }
}

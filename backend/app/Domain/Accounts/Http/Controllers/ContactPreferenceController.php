<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\ContactPreferenceResource;
use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContactPreferenceController extends Controller
{
    private const CHANNELS = ['email', 'sms', 'whatsapp', 'phone'];

    public function index(int $account, int $contact): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $parent = Account::query()->findOrFail($account);
        $record = $parent->contacts()->findOrFail($contact);

        return ContactPreferenceResource::collection($record->communicationPreferences()->orderBy('channel')->get());
    }

    /**
     * Records consent for one channel (`channel`) or for several at once (`channels`).
     *
     * Consent is still stored one row per channel, so suppression, weekly caps and
     * audience exclusions keep working per channel. With `channels` the same status,
     * source and legal basis are applied to every listed channel in one transaction
     * and the response is the list of updated preferences.
     */
    public function update(Request $request, int $account, int $contact): ContactPreferenceResource|AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $parent = Account::query()->findOrFail($account);
        $record = $parent->contacts()->findOrFail($contact);
        $data = $request->validate([
            'channel' => ['required_without:channels', Rule::in(self::CHANNELS)],
            'channels' => ['required_without:channel', 'array', 'min:1'],
            'channels.*' => ['distinct', Rule::in(self::CHANNELS)],
            'consent_status' => ['required', Rule::in(['unknown', 'granted', 'withdrawn'])],
            'consented_at' => ['sometimes', 'nullable', 'date'],
            'consent_source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'legal_basis' => ['sometimes', 'nullable', 'string', 'max:120'],
            'preferences' => ['sometimes', 'array'],
        ]);
        $multiple = array_key_exists('channels', $data);
        /** @var list<string> $channels */
        $channels = $multiple ? array_values($data['channels']) : [$data['channel']];
        unset($data['channel'], $data['channels']);

        $saved = DB::transaction(fn () => collect($channels)->map(fn (string $channel) => $this->save($parent, $record, $channel, $data)));

        return $multiple ? ContactPreferenceResource::collection($saved) : new ContactPreferenceResource($saved->first());
    }

    /** @param array<string, mixed> $data */
    private function save(Account $parent, Contact $record, string $channel, array $data): ContactCommunicationPreference
    {
        $existing = $record->communicationPreferences()->where('channel', $channel)->first();
        if ($data['consent_status'] === 'granted') {
            $data['consent_source'] = ($data['consent_source'] ?? null) ?: $existing?->consent_source;
            $data['legal_basis'] = ($data['legal_basis'] ?? null) ?: $existing?->legal_basis;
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

        return $record->communicationPreferences()->updateOrCreate(['channel' => $channel], $data);
    }
}

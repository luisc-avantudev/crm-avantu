<?php

namespace App\Domain\Integrations\Http\Controllers\PublicApi;

use App\Domain\Accounts\Http\Resources\AccountResource;
use App\Domain\Accounts\Models\Account;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Accounts through the public API. Identifiers can be looked up by document,
 * email or phone, the same keys the order ingestion resolves identities with.
 *
 * @tags API pública v1
 */
class PublicAccountController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'document_number' => ['sometimes', 'string', 'max:80'],
            'email' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'string', 'max:40'],
            'updated_since' => ['sometimes', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return AccountResource::collection(Account::query()
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->whereLike('name', "%{$search}%"))
            ->when($filters['document_number'] ?? null, fn ($query, string $document) => $query->where('document_number', mb_strtoupper(preg_replace('/[^[:alnum:]]/u', '', $document) ?? '')))
            ->when($filters['email'] ?? null, fn ($query, string $email) => $query->whereRaw('LOWER(email) = ?', [mb_strtolower($email)]))
            ->when($filters['phone'] ?? null, fn ($query, string $phone) => $query->where('phone', $phone))
            ->when($filters['updated_since'] ?? null, fn ($query, string $since) => $query->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 25)));
    }

    public function show(int $account): AccountResource
    {
        return new AccountResource(Account::query()->with('contacts')->findOrFail($account));
    }
}

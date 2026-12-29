<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Actions\DuplicateAccounts;
use App\Domain\Accounts\Http\Resources\DuplicateAccountResource;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/** @tags Cuentas */
class DuplicateAccountController extends Controller
{
    public function __construct(private readonly DuplicateAccounts $duplicates) {}

    /** Documents held by more than one account, with those accounts (the first one is the best to keep). */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $this->duplicates->groups((int) ($data['per_page'] ?? 25));

        return response()->json([
            'data' => array_map(fn (array $group) => [
                'document_number' => $group['document_number'],
                'accounts' => DuplicateAccountResource::collection($group['accounts'])->resolve($request),
            ], $page->items()),
            'meta' => ['total' => $page->total(), 'per_page' => $page->perPage(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** The accounts that already have a document, to warn before saving. */
    public function check(Request $request): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $data = $request->validate([
            'document_number' => ['required', 'string', 'max:80'],
            'except' => ['sometimes', 'integer', 'min:1'],
        ]);

        return DuplicateAccountResource::collection($this->duplicates->of($data['document_number'], isset($data['except']) ? (int) $data['except'] : null));
    }
}

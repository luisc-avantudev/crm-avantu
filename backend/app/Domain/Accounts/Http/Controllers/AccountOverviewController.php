<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\AccountActivityResource;
use App\Domain\Accounts\Http\Resources\AccountResource;
use App\Domain\Accounts\Http\Resources\OrderResource;
use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;

class AccountOverviewController extends Controller
{
    /** @return array<string, mixed> */
    public function __invoke(int $account): array
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $record = Account::query()->with('contacts.communicationPreferences')->withCount('orders')->findOrFail($account);
        $linked = [];
        // Every object that links to accounts (not catalogs), even with no records yet, so the
        // account screen can show its fields with their labels and offer to add the first one.
        foreach (CustomObjectType::query()->where('is_catalog', false)->orderBy('label')->get() as $type) {
            $items = CustomRecord::query()->where('object_type_id', $type->id)->where('account_id', $record->id)->orderBy('id')->limit(100)->get();
            $linked[] = [
                'object' => $type->label,
                'plural_label' => $type->plural_label,
                'key' => $type->key,
                'fields' => $type->fields ?? [],
                'records' => $items->map(fn ($item) => ['id' => $item->id, 'data' => $item->data]),
            ];
        }

        return [
            'data' => (new AccountResource($record))->toArray(request()),
            'activities' => $record->activities()->with('actor')->orderByDesc('occurred_at')->limit(50)->get()->map(fn ($item) => (new AccountActivityResource($item))->toArray(request()))->values(),
            'orders' => $record->orders()->with(['account', 'items'])->orderByDesc('occurred_at')->limit(50)->get()->map(fn ($item) => (new OrderResource($item))->toArray(request()))->values(),
            'linked_objects' => $linked,
        ];
    }
}

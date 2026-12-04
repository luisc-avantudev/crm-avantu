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
        foreach (CustomObjectType::query()->orderBy('label')->get() as $type) {
            $items = CustomRecord::query()->with('account')->where('object_type_id', $type->id)->where('account_id', $record->id)->orderByDesc('updated_at')->limit(100)->get();
            if ($items->isNotEmpty()) {
                $linked[] = ['object' => $type->label, 'key' => $type->key, 'records' => $items->map(fn ($item) => ['id' => $item->id, 'data' => $item->data])];
            }
        }

        return [
            'data' => (new AccountResource($record))->toArray(request()),
            'activities' => $record->activities()->with('actor')->orderByDesc('occurred_at')->limit(50)->get()->map(fn ($item) => (new AccountActivityResource($item))->toArray(request()))->values(),
            'orders' => $record->orders()->with(['account', 'items'])->orderByDesc('occurred_at')->limit(50)->get()->map(fn ($item) => (new OrderResource($item))->toArray(request()))->values(),
            'linked_objects' => $linked,
        ];
    }
}

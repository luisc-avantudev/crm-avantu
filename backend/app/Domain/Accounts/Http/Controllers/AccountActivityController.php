<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\AccountActivityResource;
use App\Domain\Accounts\Models\Account;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** @tags Actividades */
class AccountActivityController extends Controller
{
    public function index(int $account): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $activities = Account::query()->findOrFail($account)->activities()
            ->with('actor')->orderByDesc('occurred_at')->paginate(50);

        return AccountActivityResource::collection($activities);
    }

    public function store(Request $request, int $account): AccountActivityResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $parent = Account::query()->findOrFail($account);
        $data = $request->validate([
            'type' => ['required', Rule::in(['note', 'task', 'call', 'email', 'meeting'])],
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:10000'],
            'occurred_at' => ['sometimes', 'date'],
            'due_at' => ['nullable', 'date', 'required_if:type,task'],
        ]);
        $data['actor_id'] = $request->user()?->getKey();
        $data['occurred_at'] ??= now();

        return new AccountActivityResource($parent->activities()->create($data)->load('actor'));
    }

    public function update(Request $request, int $account, int $activity): AccountActivityResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = Account::query()->findOrFail($account)->activities()->findOrFail($activity);
        if ($record->type !== 'task') {
            throw ValidationException::withMessages(['activity' => 'Solo se pueden completar tareas.']);
        }

        $data = $request->validate(['completed' => ['required', 'boolean']]);
        $record->update(['completed_at' => $data['completed'] ? now() : null]);

        return new AccountActivityResource($record->load('actor'));
    }
}

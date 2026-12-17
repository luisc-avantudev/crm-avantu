<?php

namespace App\Domain\Forms\Http\Controllers;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Forms\Actions\IssueFormLink;
use App\Domain\Forms\Http\Requests\DataFormRequest;
use App\Domain\Forms\Http\Resources\DataFormResource;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Forms\Models\DataFormLink;
use App\Domain\Forms\Support\FormFields;
use App\Domain\Forms\Support\FormVerification;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Data forms ("enlaces mágicos"): the tenant designs what to ask its customers;
 * each customer gets a personal link in a campaign, a journey or by hand.
 * See docs/formularios.md.
 *
 * @tags Formularios
 */
class DataFormController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $data = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:160'],
            'active' => ['sometimes', 'nullable', 'boolean'],
        ]);
        $forms = $this->withStats(DataForm::query())
            ->with('objectType')
            ->when($data['search'] ?? null, fn ($query, $search) => $query->where('name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%'))
            ->when(array_key_exists('active', $data) && $data['active'] !== null, fn ($query) => $query->where('is_active', (bool) $data['active']))
            ->orderByDesc('is_active')->orderBy('name')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return DataFormResource::collection($forms);
    }

    /** What a form can ask for: account data and each object's fields; and the customer checks. */
    public function options(): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return response()->json(['data' => [
            'account_fields' => FormFields::accountCatalog(),
            'objects' => CustomObjectType::query()->where('is_catalog', false)->orderBy('label')->get()
                ->map(fn (CustomObjectType $type) => ['id' => $type->id, 'key' => $type->key, 'label' => $type->label, 'plural_label' => $type->plural_label, 'fields' => FormFields::objectCatalog($type)])
                ->values(),
            'verifications' => [
                ['key' => 'document_last4', 'label' => 'Últimos 4 dígitos del documento', 'hint' => FormVerification::HINTS['document_last4']],
                ['key' => 'phone_last4', 'label' => 'Últimos 4 dígitos del teléfono', 'hint' => FormVerification::HINTS['phone_last4']],
                ['key' => 'none', 'label' => 'Sin verificación (solo el enlace)', 'hint' => 'El enlace es personal y no se puede adivinar, pero quien lo reciba reenviado podrá abrirlo.'],
            ],
        ]]);
    }

    public function show(int $form): DataFormResource
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return new DataFormResource($this->withStats(DataForm::query())->with('objectType')->findOrFail($form));
    }

    public function store(DataFormRequest $request): JsonResponse
    {
        $values = $request->values();
        $form = DataForm::query()->create([...$values, 'key' => $this->uniqueKey($values['name']), 'created_by' => $request->user()?->id]);

        return (new DataFormResource($form->load('objectType')))->response()->setStatusCode(201);
    }

    public function update(DataFormRequest $request, int $form): DataFormResource
    {
        $model = DataForm::query()->findOrFail($form);
        $model->update($request->values());

        return new DataFormResource($this->withStats(DataForm::query())->with('objectType')->findOrFail($model->id));
    }

    /** Deleting a form also turns off every link already sent. */
    public function destroy(int $form): Response
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        DataForm::query()->findOrFail($form)->delete();

        return response()->noContent();
    }

    /** The links sent: to whom, from where and whether the customer answered. */
    public function links(Request $request, int $form): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $model = DataForm::query()->findOrFail($form);
        $data = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(['submitted', 'pending', 'opened', 'expired', 'locked'])],
            'account_id' => ['sometimes', 'nullable', 'integer'],
            'search' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);
        $links = $model->links()->with('account:id,name')
            ->when($data['account_id'] ?? null, fn ($query, $id) => $query->where('account_id', $id))
            ->when($data['search'] ?? null, fn ($query, $search) => $query->whereHas('account', fn ($accounts) => $accounts->where('name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%')))
            ->when(($data['status'] ?? null) === 'submitted', fn ($query) => $query->whereNotNull('submitted_at'))
            ->when(($data['status'] ?? null) === 'opened', fn ($query) => $query->whereNotNull('opened_at')->whereNull('submitted_at'))
            ->when(($data['status'] ?? null) === 'pending', fn ($query) => $query->whereNull('submitted_at')->whereNull('revoked_at')->whereNull('locked_at')->where('expires_at', '>', now()))
            ->when(($data['status'] ?? null) === 'expired', fn ($query) => $query->whereNull('submitted_at')->where('expires_at', '<=', now()))
            ->when(($data['status'] ?? null) === 'locked', fn ($query) => $query->whereNotNull('locked_at'))
            ->orderByDesc('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return response()->json([
            'data' => collect($links->items())->map(fn (DataFormLink $link) => $this->link($link))->values(),
            'meta' => ['current_page' => $links->currentPage(), 'last_page' => $links->lastPage(), 'per_page' => $links->perPage(), 'total' => $links->total()],
        ]);
    }

    /** The account's personal link, to copy and send by hand (made if it has none open). */
    public function issue(Request $request, int $form, IssueFormLink $issue): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $model = DataForm::query()->findOrFail($form);
        abort_unless($model->is_active, 422, 'El formulario está desactivado: actívalo para generar enlaces.');
        $data = $request->validate(['account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('tenant_id', app(TenantContext::class)->id())]]);
        $link = $issue->handle($model, (int) $data['account_id']);

        return response()->json(['data' => $this->link($link->load('account:id,name'), withUrl: true)]);
    }

    /** Turns one link off: the customer sees that it is no longer valid. */
    public function revoke(int $form, int $link): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $model = DataFormLink::query()->where('form_id', $form)->findOrFail($link);
        $model->forceFill(['revoked_at' => $model->revoked_at ?? now(), 'session_hash' => null, 'session_expires_at' => null])->save();

        return response()->json(['data' => $this->link($model->load('account:id,name'))]);
    }

    /** @return array<string, mixed> */
    private function link(DataFormLink $link, bool $withUrl = false): array
    {
        return [
            'id' => $link->id,
            'account_id' => $link->account_id,
            'account_name' => $link->relationLoaded('account') ? $link->account->name : null,
            'source' => $link->source,
            'campaign_id' => $link->campaign_id,
            'state' => $link->state(),
            'url' => $withUrl ? IssueFormLink::url($link->token) : null,
            'expires_at' => $link->expires_at->toIso8601String(),
            'opened_at' => $link->opened_at?->toIso8601String(),
            'submitted_at' => $link->submitted_at?->toIso8601String(),
            'submissions' => $link->submissions,
            'failed_attempts' => $link->failed_attempts,
            'created_at' => $link->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Builder<DataForm>  $query
     * @return Builder<DataForm>
     */
    private function withStats(Builder $query): Builder
    {
        return $query->withCount([
            'links',
            'links as opened_count' => fn ($links) => $links->whereNotNull('opened_at'),
            'links as submitted_count' => fn ($links) => $links->whereNotNull('submitted_at'),
        ]);
    }

    private function uniqueKey(string $name): string
    {
        $base = Str::of(Str::ascii($name))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->limit(40, '')->toString() ?: 'formulario';
        $key = $base;
        for ($suffix = 2; DataForm::query()->where('key', $key)->exists(); $suffix++) {
            $key = $base.'_'.$suffix;
        }

        return $key;
    }
}

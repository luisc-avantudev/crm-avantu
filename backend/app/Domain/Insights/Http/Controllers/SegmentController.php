<?php

namespace App\Domain\Insights\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Insights\Actions\EvaluateSegment;
use App\Domain\Insights\Models\Segment;
use App\Domain\Insights\Models\SegmentMembership;
use App\Domain\Insights\Segments\SegmentFields;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

/** @tags Segmentos */
class SegmentController extends Controller
{
    /** @return LengthAwarePaginator<int, Segment> */
    public function index(): LengthAwarePaginator
    {
        $this->guard();

        return Segment::query()
            ->withCount(['memberships as members_count' => fn ($query) => $query->whereNull('exited_at')])
            ->orderBy('name')
            ->paginate(100);
    }

    /** Fields and operators the rule builder can use. */
    public function fields(): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => ['fields' => (new SegmentFields)->keys(), 'operators' => SegmentFields::OPERATORS]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->guard(manage: true);
        $segment = Segment::query()->create($this->validated($request));

        return response()->json(['data' => $segment], 201);
    }

    public function update(Request $request, Segment $segment): JsonResponse
    {
        $this->guard(manage: true);
        $segment->update($this->validated($request, $segment));

        return response()->json(['data' => $segment]);
    }

    public function destroy(Segment $segment): Response
    {
        $this->guard(manage: true);
        $segment->delete();

        return response()->noContent();
    }

    /**
     * Current accounts of the segment, newest first, 50 per page. `search`
     * filters by account name, email, phone or document.
     *
     * @return LengthAwarePaginator<int, SegmentMembership>
     */
    public function members(Request $request, Segment $segment): LengthAwarePaginator
    {
        $this->guard();
        $request->validate(['search' => ['nullable', 'string', 'max:120']]);
        $search = $request->string('search')->trim()->toString();

        return $segment->memberships()->whereNull('exited_at')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->whereHas('account', fn (Builder $account) => $account->where(fn (Builder $match) => $match
                    ->where('name', 'ILIKE', $like)
                    ->orWhere('email', 'ILIKE', $like)
                    ->orWhere('phone', 'ILIKE', $like)
                    ->orWhere('document_number', 'ILIKE', $like)));
            })
            ->with('account:id,name,type,email,phone')
            ->orderByDesc('entered_at')
            ->paginate(50)
            ->withQueryString();
    }

    public function evaluate(Segment $segment, EvaluateSegment $evaluate): JsonResponse
    {
        $this->guard(manage: true);

        return response()->json(['data' => ['members_count' => $evaluate->handle($segment)]]);
    }

    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Segment $segment = null): array
    {
        $required = $segment === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'key' => [$required, 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/',
                Rule::unique('segments', 'key')->where('tenant_id', app(TenantContext::class)->id())->ignore($segment?->id)],
            'name' => [$required, 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'rules' => ['sometimes', 'array:operator,conditions'],
            'rules.operator' => ['required_with:rules', 'in:and,or'],
            'rules.conditions' => ['required_with:rules', 'array', 'max:30'],
            'rules.conditions.*.field' => ['required', 'string', 'max:120'],
            'rules.conditions.*.operator' => ['required', Rule::in(SegmentFields::OPERATORS)],
            'rules.conditions.*.value' => ['nullable', 'string', 'max:255'],
        ]);

        $fields = new SegmentFields;
        foreach ($data['rules']['conditions'] ?? [] as $i => $condition) {
            $expression = $fields->expression($condition['field']);
            if ($expression === null) {
                throw ValidationException::withMessages(["rules.conditions.{$i}.field" => 'El campo no existe o no está activo.']);
            }
            $needsValue = ! in_array($condition['operator'], ['is_set', 'is_not_set'], true);
            if ($needsValue && $condition['operator'] !== 'contains' && $expression['numeric'] && ! is_numeric($condition['value'] ?? null)) {
                throw ValidationException::withMessages(["rules.conditions.{$i}.value" => 'Este campo solo admite números.']);
            }
        }

        return $data;
    }
}

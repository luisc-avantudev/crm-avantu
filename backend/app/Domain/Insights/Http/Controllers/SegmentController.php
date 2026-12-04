<?php

namespace App\Domain\Insights\Http\Controllers;

use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Identity\Permissions;
use App\Domain\Insights\Actions\EvaluateSegment;
use App\Domain\Insights\Models\Segment;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

class SegmentController extends Controller
{
    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }

    public function index()
    {
        $this->guard();

        return Segment::query()->withCount(['memberships as members_count' => fn ($q) => $q->whereNull('exited_at')])->orderBy('name')->paginate(50);
    }

    public function store(Request $request)
    {
        $this->guard(true);
        $data = $this->validateData($request);
        $segment = Segment::query()->create($data);

        return response()->json(['data' => $segment], 201);
    }

    public function update(Request $request, Segment $segment)
    {
        $this->guard(true);
        $segment->update($this->validateData($request, true));

        return response()->json(['data' => $segment]);
    }

    public function destroy(Segment $segment)
    {
        $this->guard(true);
        $segment->delete();

        return response()->noContent();
    }

    public function members(Segment $segment)
    {
        $this->guard();

        return $segment->memberships()->whereNull('exited_at')->with('account:id,name,type,email,phone')->orderByDesc('entered_at')->paginate(50);
    }

    public function evaluate(Segment $segment, EvaluateSegment $evaluate)
    {
        $this->guard(true);

        return response()->json(['data' => ['members_count' => $evaluate->handle($segment)]]);
    }

    private function validateData(Request $request, bool $partial = false): array
    {
        $data = $request->validate(['key' => [$partial ? 'sometimes' : 'required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/'], 'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:160'], 'description' => ['sometimes', 'nullable', 'string', 'max:2000'], 'is_active' => ['sometimes', 'boolean'], 'rules' => ['sometimes', 'array:operator,conditions'], 'rules.operator' => ['required_with:rules', 'in:and,or'], 'rules.conditions' => ['required_with:rules', 'array', 'max:30'], 'rules.conditions.*.field' => ['required', 'string', 'max:120'], 'rules.conditions.*.operator' => ['required', 'in:=,!=,>,>=,<,<=,contains,is_set,is_not_set'], 'rules.conditions.*.value' => ['nullable', 'string', 'max:255']]);
        if (isset($data['rules'])) {
            $base = ['name', 'type', 'zone', 'score.priority', 'score.churn_risk', 'score.second_purchase_probability', 'score.promo_sensitivity'];
            $custom = FieldDefinition::query()->where('entity_type', 'account')->where('is_active', true)->pluck('key')->all();
            foreach ($data['rules']['conditions'] as $i => $condition) {
                $field = $condition['field'];
                $valid = in_array($field, $base, true) || (preg_match('/^custom_fields\.([a-z][a-z0-9_]*)$/', $field, $m) && in_array($m[1], $custom, true));
                if (! $valid) {
                    throw ValidationException::withMessages(["rules.conditions.$i.field" => 'El campo no existe o no está activo.']);
                }
            }
        }

return $data;
    }
}

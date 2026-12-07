<?php

namespace App\Domain\Sales\Http\Controllers;

use App\Domain\Sales\Actions\CaptureLead;
use App\Domain\Sales\Actions\ConvertLead;
use App\Domain\Sales\Actions\ImportLeads;
use App\Domain\Sales\Http\Concerns\GuardsSales;
use App\Domain\Sales\Http\Requests\ConvertLeadRequest;
use App\Domain\Sales\Http\Requests\LeadRequest;
use App\Domain\Sales\Http\Resources\LeadResource;
use App\Domain\Sales\Models\Lead;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Leads: capture by hand or from a file, qualification and conversion into
 * account, contact and opportunity. The web form and the public API capture
 * them too (LeadCaptureController, PublicLeadController).
 *
 * @tags Ventas B2B
 */
class LeadController extends Controller
{
    use GuardsSales;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->guard();
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in([...Lead::STATUSES, 'active'])],
            'source' => ['sometimes', Rule::in(Lead::SOURCES)],
            'owner_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $leads = Lead::query()->with(['owner:id,name', 'account:id,name'])
            ->when($filters['status'] ?? null, fn ($query, string $status) => $status === 'active' ? $query->whereIn('status', ['new', 'contacted', 'qualified']) : $query->where('status', $status))
            ->when($filters['source'] ?? null, fn ($query, string $source) => $query->where('source', $source))
            ->when($filters['owner_id'] ?? null, fn ($query, int $owner) => $query->where('owner_id', $owner))
            ->when($filters['search'] ?? null, function ($query, string $search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($search)).'%';
                $query->where(fn ($query) => $query->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(company) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]));
            })
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        return LeadResource::collection($leads);
    }

    public function store(LeadRequest $request, CaptureLead $capture): JsonResponse
    {
        $data = $request->validated();
        $data['owner_id'] ??= $request->user()?->getKey();
        $lead = $capture->handle('manual', $data)['lead'];
        if (isset($data['status'])) {
            $lead->update(['status' => $data['status'], 'disqualified_reason' => $data['disqualified_reason'] ?? null]);
        }

        return (new LeadResource($lead->load(['owner:id,name', 'account:id,name'])))->response()->setStatusCode(201);
    }

    public function update(LeadRequest $request, int $lead): LeadResource
    {
        $record = Lead::query()->findOrFail($lead);
        if ($record->status === 'converted') {
            throw ValidationException::withMessages(['lead' => 'Un lead convertido ya no se edita: trabaja sobre su cuenta y su oportunidad.']);
        }
        $data = $request->validated();
        if (isset($data['status']) && $data['status'] !== 'disqualified') {
            $data['disqualified_reason'] = null;
        }
        $record->update($data);

        return new LeadResource($record->refresh()->load(['owner:id,name', 'account:id,name']));
    }

    public function destroy(int $lead): Response
    {
        $this->guard(manage: true);
        Lead::query()->findOrFail($lead)->delete();

        return response()->noContent();
    }

    public function convert(ConvertLeadRequest $request, int $lead, ConvertLead $convert): LeadResource
    {
        $record = Lead::query()->findOrFail($lead);

        return new LeadResource($convert->handle($record, $request->validated())->load(['owner:id,name', 'account:id,name']));
    }

    /** Imports leads from a CSV or Excel file with recognizable headers (see ImportLeads). */
    public function import(Request $request, ImportLeads $import): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:csv,txt,xlsx']]);
        $file = $data['file'];
        try {
            $result = $import->handle($file->getContent(), strtolower($file->getClientOriginalExtension()), $file->getClientOriginalName(), $request->user()?->getKey());
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        return response()->json(['data' => $result]);
    }
}

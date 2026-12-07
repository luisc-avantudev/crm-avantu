<?php

namespace App\Domain\Sales\Http\Controllers;

use App\Domain\Accounts\Models\Contact;
use App\Domain\Insights\Jobs\RecalculateAccountInsightsJob;
use App\Domain\Sales\Actions\AcceptQuote;
use App\Domain\Sales\Actions\RecordSalesActivity;
use App\Domain\Sales\Actions\SaveQuote;
use App\Domain\Sales\Actions\SendQuote;
use App\Domain\Sales\Http\Concerns\GuardsSales;
use App\Domain\Sales\Http\Requests\QuoteRequest;
use App\Domain\Sales\Http\Resources\QuoteResource;
use App\Domain\Sales\Models\Quote;
use App\Domain\Sales\Support\QuotePdf;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Quotes: draft, PDF, email, acceptance (→ order) and rejection.
 *
 * @tags Ventas B2B
 */
class QuoteController extends Controller
{
    use GuardsSales;

    private const WITH = ['account:id,name,document_number,document_type,email,phone', 'contact', 'opportunity:id,name', 'creator:id,name'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->guard();
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in([...Quote::STATUSES, 'open'])],
            'account_id' => ['sometimes', 'integer', 'min:1'],
            'opportunity_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $today = now()->toDateString();
        $quotes = Quote::query()->with(self::WITH)
            ->when($filters['status'] ?? null, fn ($query, string $status) => match ($status) {
                'open' => $query->whereIn('status', ['draft', 'sent'])->where(fn ($query) => $query->where('status', 'draft')->orWhereNull('valid_until')->orWhere('valid_until', '>=', $today)),
                'sent' => $query->where('status', 'sent')->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $today)),
                'expired' => $query->where(fn ($query) => $query->where('status', 'expired')->orWhere(fn ($query) => $query->where('status', 'sent')->where('valid_until', '<', $today))),
                default => $query->where('status', $status),
            })
            ->when($filters['account_id'] ?? null, fn ($query, int $account) => $query->where('account_id', $account))
            ->when($filters['opportunity_id'] ?? null, fn ($query, int $opportunity) => $query->where('opportunity_id', $opportunity))
            ->when($filters['search'] ?? null, function ($query, string $search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($search)).'%';
                $query->where(fn ($query) => $query->whereRaw('LOWER(number) LIKE ?', [$like])->orWhereHas('account', fn ($account) => $account->whereRaw('LOWER(name) LIKE ?', [$like])));
            })
            ->orderByDesc('issued_on')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        return QuoteResource::collection($quotes);
    }

    public function show(int $quote): QuoteResource
    {
        $this->guard();

        return new QuoteResource(Quote::query()->with([...self::WITH, 'items'])->findOrFail($quote));
    }

    public function store(QuoteRequest $request, SaveQuote $save, RecordSalesActivity $activity): JsonResponse
    {
        $data = $request->validated();
        $this->checkContact($data);
        $quote = $save->handle($data);
        $activity->handle($quote->account_id, "Cotización {$quote->number} creada");

        return (new QuoteResource($quote->load([...self::WITH, 'items'])))->response()->setStatusCode(201);
    }

    public function update(QuoteRequest $request, int $quote, SaveQuote $save): QuoteResource
    {
        $record = Quote::query()->findOrFail($quote);
        $data = $request->validated();
        $this->checkContact([...['account_id' => $record->account_id], ...$data]);

        return new QuoteResource($save->handle($data, $record)->load([...self::WITH, 'items']));
    }

    public function destroy(int $quote): Response
    {
        $this->guard(manage: true);
        $record = Quote::query()->findOrFail($quote);
        if (! $record->isEditable()) {
            throw ValidationException::withMessages(['quote' => 'Solo se elimina una cotización en borrador.']);
        }
        $record->delete();

        return response()->noContent();
    }

    public function pdf(int $quote, QuotePdf $pdf, TenantContext $context): Response
    {
        $this->guard();
        $record = Quote::query()->findOrFail($quote);

        return response($pdf->render($record, $context->getOrFail()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$record->number.'.pdf"',
        ]);
    }

    public function send(Request $request, int $quote, SendQuote $send): QuoteResource
    {
        $this->guard(manage: true);
        $data = $request->validate(['to' => ['nullable', 'email', 'max:254'], 'message' => ['nullable', 'string', 'max:5000']]);

        return new QuoteResource($send->handle(Quote::query()->findOrFail($quote), $data['to'] ?? null, $data['message'] ?? null)->load([...self::WITH, 'items']));
    }

    public function accept(int $quote, AcceptQuote $accept, TenantContext $context): QuoteResource
    {
        $this->guard(manage: true);
        $record = $accept->handle(Quote::query()->findOrFail($quote));
        if ($record->order_id !== null) {
            dispatch(new RecalculateAccountInsightsJob((int) $context->id(), [$record->account_id]));
        }

        return new QuoteResource($record->load([...self::WITH, 'items']));
    }

    public function reject(Request $request, int $quote, RecordSalesActivity $activity): QuoteResource
    {
        $this->guard(manage: true);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], ['reason.required' => 'Indica por qué el cliente rechazó la cotización.']);
        $record = Quote::query()->findOrFail($quote);
        if (! in_array($record->status, ['draft', 'sent'], true)) {
            throw ValidationException::withMessages(['quote' => 'Esta cotización ya fue cerrada.']);
        }
        $record->update(['status' => 'rejected', 'rejected_at' => now(), 'rejection_reason' => $data['reason']]);
        $activity->handle($record->account_id, "Cotización {$record->number} rechazada", 'Motivo: '.$data['reason']);

        return new QuoteResource($record->load([...self::WITH, 'items']));
    }

    /** A new draft with the same lines (to re-quote an expired or rejected quote). Prices are kept as quoted. */
    public function duplicate(int $quote, SaveQuote $save): JsonResponse
    {
        $this->guard(manage: true);
        $record = Quote::query()->with('items')->findOrFail($quote);
        $copy = DB::transaction(fn () => $save->handle([
            'account_id' => $record->account_id, 'opportunity_id' => $record->opportunity_id, 'contact_id' => $record->contact_id,
            'price_list_id' => $record->price_list_id, 'notes' => $record->notes, 'terms' => $record->terms,
            'items' => $record->items->map(fn ($item) => [
                'product_id' => $item->product_id, 'sku' => $item->sku, 'description' => $item->description, 'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price, 'discount_percent' => (float) $item->discount_percent, 'tax_percent' => (float) $item->tax_percent,
            ])->all(),
        ]));

        return (new QuoteResource($copy->load([...self::WITH, 'items'])))->response()->setStatusCode(201);
    }

    /** @param array<string, mixed> $data */
    private function checkContact(array $data): void
    {
        if (isset($data['contact_id'], $data['account_id']) && ! Contact::query()->whereKey($data['contact_id'])->where('account_id', $data['account_id'])->exists()) {
            throw ValidationException::withMessages(['contact_id' => 'El contacto no pertenece a la cuenta.']);
        }
    }
}

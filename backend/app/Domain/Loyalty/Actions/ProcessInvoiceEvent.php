<?php

namespace App\Domain\Loyalty\Actions;

use App\Domain\Accounts\Actions\ResolveAccountIdentity;
use App\Domain\Accounts\Models\Account;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Loyalty\Esuite\InvoiceEvent;
use App\Domain\Loyalty\Esuite\InvoiceEventParser;
use App\Domain\Loyalty\Models\LoyaltyEvent;
use App\Domain\Loyalty\Models\LoyaltyMovement;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Loyalty\Support\LoyaltySettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turns an invoice event into points: redeems the rewards given in it and earns
 * for what was paid. Each invoice counts once, however many times it arrives.
 */
final class ProcessInvoiceEvent
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly InvoiceEventParser $parser,
        private readonly ResolveAccountIdentity $identity,
        private readonly RecordPoints $points,
    ) {}

    public function handle(LoyaltyEvent $event): LoyaltyEvent
    {
        try {
            [$status, $detail] = DB::transaction(fn (): array => $this->process($event));
        } catch (Throwable $exception) {
            report($exception);
            [$status, $detail] = [LoyaltyEvent::FAILED, 'Ocurrió un error al procesar el evento. Puedes reintentarlo.'];
        }
        $event->update(['status' => $status, 'detail' => $detail, 'processed_at' => now()]);

        return $event;
    }

    /** @return array{0: string, 1: string|null} */
    private function process(LoyaltyEvent $event): array
    {
        $tenant = $this->context->getOrFail();
        $invoice = $this->parser->parse($event->payload, $tenant->timezone);
        if ($invoice === null) {
            return [LoyaltyEvent::REVIEW, 'No se reconoce una factura en lo que envió eSuite.'];
        }
        $number = (string) LoyaltyMovement::normalizeInvoice($invoice->number);
        $event->invoice_number = $number;
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["{$tenant->id}:loyalty:{$number}"]);

        $recorded = LoyaltyMovement::query()->where('invoice_number', $number)->get();
        if ($invoice->voided) {
            return $recorded->isEmpty()
                ? [LoyaltyEvent::IGNORED, 'Factura anulada.']
                : [LoyaltyEvent::REVIEW, 'La factura se anuló después de registrar sus puntos. Corrige el saldo del cliente si hace falta.'];
        }
        if ($invoice->document === null || in_array(preg_replace('/\D+/', '', $invoice->document), $this->anonymousDocuments(), true)) {
            return [LoyaltyEvent::IGNORED, 'Venta sin cliente identificado.'];
        }
        $matches = $this->identity->matches($invoice->document, null, null);
        $account = $matches->first();
        if ($account === null) {
            return [LoyaltyEvent::UNMATCHED, 'Ninguna cuenta tiene el documento de la factura.'];
        }
        if ($matches->count() > 1) {
            return [LoyaltyEvent::REVIEW, 'Varias cuentas tienen el documento de la factura. Fusiónalas y reintenta.'];
        }
        if ($invoice->total === null || $invoice->total < 0) {
            return [LoyaltyEvent::REVIEW, $invoice->total === null ? 'La factura no trae el total.' : 'La factura tiene un total negativo: puede ser una devolución.'];
        }

        $details = ['source' => $event->source, 'invoice_number' => $number, 'event_id' => $event->id, 'occurred_at' => $invoice->occurredAt ?? now()];
        $created = 0;
        $problem = null;
        // First what is redeemed: the points of a purchase cannot pay for a reward in the same invoice.
        if (! $recorded->contains('type', LoyaltyMovement::REDEEM)) {
            try {
                $created += $this->redeem($account, $invoice, $details);
            } catch (ValidationException $exception) {
                $problem = 'No se descontó el premio entregado. '.$exception->getMessage();
            }
        }
        $earned = LoyaltySettings::of($tenant)->pointsFor($invoice->total);
        if ($earned > 0 && ! $recorded->contains('type', LoyaltyMovement::EARN)) {
            $this->points->handle($account, LoyaltyMovement::EARN, $earned, [...$details, 'purchase_amount' => $invoice->total]);
            $created++;
        }

        return match (true) {
            $problem !== null => [LoyaltyEvent::REVIEW, $problem],
            $created > 0, $recorded->contains('event_id', $event->id) => [LoyaltyEvent::PROCESSED, null],
            $recorded->isNotEmpty() => [LoyaltyEvent::DUPLICATE, 'Los puntos de esta factura ya estaban registrados.'],
            default => [LoyaltyEvent::IGNORED, 'La compra no alcanza para un punto.'],
        };
    }

    /**
     * Invoice lines with a reward's product code and no charge are rewards given
     * to the customer. All of them are redeemed or none is.
     *
     * @param  array<string, mixed>  $details
     */
    private function redeem(Account $account, InvoiceEvent $invoice, array $details): int
    {
        $given = array_filter($invoice->lines, fn (array $line): bool => $line['total'] == 0.0 && $line['quantity'] >= 1);
        if ($given === []) {
            return 0;
        }
        $rewards = LoyaltyReward::query()->where('is_active', true)->whereIn('product_code', array_column($given, 'code'))->get()->keyBy('product_code');

        return DB::transaction(function () use ($account, $given, $rewards, $details): int {
            $count = 0;
            foreach ($given as $line) {
                $reward = $rewards->get($line['code']);
                if ($reward === null) {
                    continue;
                }
                $quantity = (int) floor($line['quantity']);
                $this->points->handle($account, LoyaltyMovement::REDEEM, $reward->points * $quantity, [
                    ...$details, 'reward_id' => $reward->id, 'reward_name' => $reward->name, 'note' => $quantity > 1 ? "{$quantity} unidades" : null,
                ]);
                $count++;
            }

            return $count;
        });
    }

    /** @return list<string> documents eSuite uses for sales without a customer ("consumidor final") */
    private function anonymousDocuments(): array
    {
        $config = Integration::query()->where('provider', 'esuite')->first()->config ?? [];

        return array_values(array_map('strval', (array) ($config['final_consumer_ids'] ?? ['222222222222'])));
    }
}

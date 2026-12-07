<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Mail\QuoteMail;
use App\Domain\Sales\Models\Quote;
use App\Domain\Sales\Support\QuotePdf;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Emails the quote PDF to the contact (or the address given) and marks the
 * quote as sent. A sent quote can be sent again (for example to another
 * person); an accepted, rejected or expired one cannot.
 */
final class SendQuote
{
    public function __construct(private readonly TenantContext $context, private readonly QuotePdf $pdf, private readonly RecordSalesActivity $activity) {}

    public function handle(Quote $quote, ?string $to = null, ?string $message = null): Quote
    {
        if (! in_array($quote->effectiveStatus(), ['draft', 'sent'], true)) {
            throw ValidationException::withMessages(['quote' => 'Esta cotización ya no se puede enviar.']);
        }
        if ($quote->items()->doesntExist()) {
            throw ValidationException::withMessages(['quote' => 'Agrega al menos un producto antes de enviar la cotización.']);
        }
        $quote->loadMissing(['contact', 'account']);
        $to ??= $quote->contact->email ?? $quote->account?->email;
        if ($to === null || $to === '') {
            throw ValidationException::withMessages(['to' => 'El contacto no tiene email: escribe la dirección de destino.']);
        }
        $tenant = $this->context->getOrFail();
        $name = $quote->contact !== null ? $quote->contact->first_name : ($quote->account->name ?? '');
        $body = $message ?: "Te enviamos la cotización {$quote->number}. La encuentras adjunta en PDF.";

        try {
            Mail::to($to)->send(new QuoteMail($tenant->name, $quote->number, $name, $body, $this->pdf->render($quote, $tenant), auth()->user()?->email));
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['to' => 'No se pudo enviar el email. Revisa la configuración de correo e intenta de nuevo.']);
        }

        $quote->update(['status' => 'sent', 'sent_at' => now(), 'sent_to' => $to]);
        $this->activity->handle($quote->account_id, "Cotización {$quote->number} enviada a {$to}", null, 'email');

        return $quote;
    }
}

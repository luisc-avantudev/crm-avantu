<?php

namespace App\Domain\Sales\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The quote email: a short message with the PDF attached. Sent at once (the PDF is already rendered). */
class QuoteMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $tenantName,
        public readonly string $number,
        public readonly string $recipientName,
        public readonly string $bodyText,
        public readonly string $pdf,
        public readonly ?string $replyToAddress = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Cotización {$this->number} · {$this->tenantName}",
            replyTo: $this->replyToAddress !== null ? [$this->replyToAddress] : [],
        );
    }

    public function content(): Content
    {
        $paragraphs = array_map(fn (string $line) => '<p style="margin:0 0 12px">'.e($line).'</p>', preg_split('/\R{2,}/', trim($this->bodyText)) ?: []);

        return new Content(htmlString: '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#14213d;line-height:1.5">'
            .'<p style="margin:0 0 12px">Hola '.e($this->recipientName).',</p>'.implode('', $paragraphs)
            .'<p style="margin:16px 0 0;color:#5b6474">'.e($this->tenantName).'</p></div>');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, "{$this->number}.pdf")->withMime('application/pdf')];
    }
}

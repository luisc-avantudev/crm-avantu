<?php

namespace App\Domain\Integrations\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells the store's staff which products just ran out while customers are
 * about to buy them again, so they can restock in time. One email per stock
 * check that opened alerts; alerts already reported are not sent again.
 */
class StockAlertsMail extends Mailable
{
    use Queueable;

    /**
     * @param  list<array{name: string, sku: string|null, quantity: string, accounts: int, units: string, group: string|null}>  $alerts
     */
    public function __construct(
        public readonly string $tenantName,
        public readonly array $alerts,
        public readonly int $horizonDays,
        public readonly int $openTotal,
    ) {}

    public function envelope(): Envelope
    {
        $count = count($this->alerts);

        return new Envelope(subject: ($count === 1 ? '1 producto agotado' : "{$count} productos agotados")." con clientes por recomprar · {$this->tenantName}");
    }

    public function content(): Content
    {
        $cell = 'padding:8px 10px;border-bottom:1px solid #e3e7ee;text-align:left';
        $rows = implode('', array_map(fn (array $alert) => '<tr>'
            .'<td style="'.$cell.'"><strong>'.e($alert['name']).'</strong>'
            .($alert['sku'] !== null || $alert['group'] !== null
                ? '<br><span style="color:#5b6474;font-size:12px">'.e(implode(' · ', array_filter([$alert['sku'], $alert['group'] !== null ? 'Grupo: '.$alert['group'] : null]))).'</span>'
                : '')
            .'</td><td style="'.$cell.'">'.e($alert['quantity']).'</td>'
            .'<td style="'.$cell.'">'.$alert['accounts'].'</td>'
            .'<td style="'.$cell.'">'.e($alert['units']).'</td></tr>', $this->alerts));
        $head = 'padding:8px 10px;border-bottom:2px solid #c9d1de;text-align:left;font-size:12px;color:#5b6474;text-transform:uppercase';
        $others = $this->openTotal - count($this->alerts);

        return new Content(htmlString: '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#14213d;line-height:1.5">'
            .'<p style="margin:0 0 12px">Estos productos se agotaron y hay clientes que deberían volver a comprarlos en los próximos '.$this->horizonDays.' días. Conviene reponerlos antes de que lleguen.</p>'
            .'<table style="border-collapse:collapse;width:100%;max-width:640px"><thead><tr>'
            .'<th style="'.$head.'">Producto</th><th style="'.$head.'">Stock</th><th style="'.$head.'">Clientes que lo necesitan</th><th style="'.$head.'">Unidades estimadas</th>'
            .'</tr></thead><tbody>'.$rows.'</tbody></table>'
            .($others > 0 ? '<p style="margin:12px 0 0">Además siguen abiertas '.$others.' '.($others === 1 ? 'alerta anterior' : 'alertas anteriores').'.</p>' : '')
            .'<p style="margin:12px 0 0">Mientras tanto, los recordatorios a esos clientes ofrecen un sustituto disponible o se posponen. El detalle está en <strong>Recompra e inventario → Alertas de agotados</strong>.</p>'
            .'<p style="margin:16px 0 0;color:#5b6474">'.e($this->tenantName).'</p></div>');
    }
}

<?php

namespace App\Domain\Communications\Templates;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fills a template with the data of one message (or with sample data for a preview).
 */
final class TemplateRenderer
{
    public function __construct(private readonly TenantContext $context) {}

    /** @param array<string, string> $values */
    public function render(?string $text, array $values): string
    {
        return preg_replace_callback(
            TemplateVariables::PATTERN,
            fn (array $match): string => $values[TemplateVariables::ALIASES[$match[1]] ?? $match[1]] ?? '',
            (string) $text,
        ) ?? '';
    }

    /**
     * @param  list<string>  $texts  the subject and body, to load only the linked objects they use
     * @return array<string, string>
     */
    public function valuesFor(CommunicationMessage $message, array $texts): array
    {
        $message->loadMissing(['account', 'contact', 'product']);
        $account = $message->account;
        $contact = $message->contact;
        $product = $message->product;
        $cycle = $message->product_id === null ? null : AccountProductCycle::query()
            ->where('account_id', $message->account_id)->where('product_id', $message->product_id)->first();

        $values = [
            'account.name' => $account->name ?? '',
            'account.email' => $account->email ?? '',
            'account.phone' => $account->phone ?? '',
            'account.zone' => $account->zone ?? '',
            'contact.first_name' => $contact->first_name ?? '',
            'contact.last_name' => $contact->last_name ?? '',
            'contact.email' => $contact->email ?? '',
            'contact.phone' => $contact->phone ?? '',
            'product.name' => $product->name ?? '',
            'product.brand' => $product->brand ?? '',
            'product.presentation' => $product->presentation ?? '',
            'product.category' => $product->category ?? '',
            'purchase.last_date' => $this->date($cycle?->last_order_at ?? $message->anchor_order_at),
            'purchase.next_date' => $this->date($cycle?->next_estimated_at),
            'purchase.habitual_brand' => $cycle->habitual_brand ?? $product->brand ?? '',
            'purchase.habitual_presentation' => $cycle->habitual_presentation ?? $product->presentation ?? '',
        ];
        foreach ($account->custom_fields ?? [] as $key => $value) {
            $values['account.fields.'.$key] = is_scalar($value) ? (string) $value : '';
        }

        $objectKeys = TemplateVariables::objectTypes(implode("\n", $texts));
        if ($objectKeys !== [] && $account !== null) {
            foreach (CustomObjectType::query()->whereIn('key', $objectKeys)->get() as $type) {
                $record = $this->linkedRecord($type, $account->id, $message->product_id);
                foreach ($record->data ?? [] as $field => $value) {
                    $values["object.{$type->key}.{$field}"] = is_scalar($value) ? (string) $value : '';
                }
            }
        }

        return $values;
    }

    /** @return array<string, string> fictitious values: a preview never shows a real customer */
    public function sampleValues(TemplateVariables $variables): array
    {
        $values = [
            'account.name' => 'Cuenta de ejemplo', 'account.email' => 'cliente@example.com', 'account.phone' => '+57 300 000 0000',
            'account.zone' => 'Norte', 'contact.first_name' => 'Andrea', 'contact.last_name' => 'Ejemplo',
            'contact.email' => 'andrea@example.com', 'contact.phone' => '+57 300 000 0000', 'product.name' => 'Producto de prueba',
            'product.brand' => 'Marca demo', 'product.presentation' => 'Presentación demo', 'product.category' => 'Categoría demo',
            'purchase.last_date' => $this->date(now()->subDays(30)), 'purchase.next_date' => $this->date(now()->addDays(5)),
            'purchase.habitual_brand' => 'Marca demo', 'purchase.habitual_presentation' => 'Presentación demo',
        ];
        foreach ($variables->catalog() as $variable) {
            $values[$variable['key']] ??= '['.$variable['label'].']';
        }

        return $values;
    }

    /**
     * The record of this type the message is about: the one on the last order line of the
     * product (for example, the pet the food was bought for), else the account's latest one.
     */
    private function linkedRecord(CustomObjectType $type, int $accountId, ?int $productId): ?CustomRecord
    {
        $fromOrder = $productId === null ? null : DB::table('order_items')
            ->join('orders', fn ($join) => $join->on('orders.tenant_id', '=', 'order_items.tenant_id')->on('orders.id', '=', 'order_items.order_id'))
            ->where('orders.account_id', $accountId)
            ->where('order_items.product_id', $productId)
            ->whereNotNull('order_items.pet_record_id')
            ->orderByDesc('orders.occurred_at')
            ->value('order_items.pet_record_id');

        $records = CustomRecord::query()->where('object_type_id', $type->id)->where('account_id', $accountId);

        return ($fromOrder !== null ? (clone $records)->whereKey($fromOrder)->first() : null)
            ?? $records->orderByDesc('updated_at')->first();
    }

    private function date(?DateTimeInterface $date): string
    {
        if ($date === null) {
            return '';
        }
        $tenant = $this->context->tenant();

        return Carbon::instance($date)
            ->setTimezone($tenant->timezone ?? config('app.timezone'))
            ->locale(str_replace('-', '_', $tenant->locale ?? 'es'))
            ->isoFormat('LL');
    }
}

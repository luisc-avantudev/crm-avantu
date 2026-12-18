<?php

namespace App\Domain\Communications\Templates;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Accounts\Models\Product;
use App\Domain\Accounts\Support\Pets;
use App\Domain\Communications\Audience\AudienceValues;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Forms\Actions\IssueFormLink;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Repurchase\Actions\BuildRepurchaseLink;
use App\Domain\Repurchase\Actions\SuggestCrossSell;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

/**
 * Fills a template with the data of one message (or with sample data for a preview).
 */
final class TemplateRenderer
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ConnectorManager $connectors,
        private readonly BuildRepurchaseLink $links,
        private readonly SuggestCrossSell $crossSell,
        private readonly IssueFormLink $formLinks,
    ) {}

    /** @param array<string, string> $values */
    public function render(?string $text, array $values): string
    {
        return preg_replace_callback(
            TemplateVariables::PATTERN,
            fn (array $match): string => $values[TemplateVariables::canonical($match[1])] ?? '',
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
        $original = $message->product;
        // A reminder whose product ran out offers the substitute chosen by the stock check.
        $substituteId = $message->metadata['substitute_product_id'] ?? null;
        $product = is_numeric($substituteId) ? (Product::query()->find((int) $substituteId) ?? $original) : $original;
        // Aliases ({{nombre}}, {{mascota}}…) count as the variable they stand for.
        $text = TemplateVariables::expand(implode("\n", $texts));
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
            'purchase.last_date' => $this->date($cycle->last_order_at ?? $message->anchor_order_at),
            'purchase.next_date' => $this->date($cycle?->next_estimated_at),
            'purchase.habitual_brand' => $cycle->habitual_brand ?? $product->brand ?? '',
            'purchase.habitual_presentation' => $cycle->habitual_presentation ?? $product->presentation ?? '',
            'product.original_name' => $original->name ?? '',
            'delivery.conditions' => RepurchaseSettings::of($this->context->getOrFail())->deliveryFor($account?->zone),
        ];
        if ($product !== null && preg_match('/{{\s*product\.(price|list_price|promotion)\s*}}/', $text) === 1) {
            $values = [...$values, ...$this->prices($product, $account?->document_number)];
        }
        if ($account !== null && str_contains($text, 'repurchase.link')) {
            $values['repurchase.link'] = $this->links->forMessage($message, 'habitual');
        }
        if ($account !== null && str_contains($text, 'repurchase.basket_link')) {
            $values['repurchase.basket_link'] = $this->links->forMessage($message, 'basket');
        }
        if ($account !== null && str_contains($text, 'cross_sell.product')) {
            $values['cross_sell.product'] = $this->crossSell->forAccount($account->id, 1)[0]['name'] ?? '';
        }
        if ($account !== null && str_contains($text, 'pet.name') && Pets::enabled()) {
            $values['pet.name'] = $this->petName($account->id, $message->product_id);
        }
        if ($account !== null && str_contains($text, 'pets.names') && Pets::enabled()) {
            $values['pets.names'] = AudienceValues::names(DB::table('custom_records')->where('account_id', $account->id)
                ->whereRaw("jsonb_exists(data, 'especie') AND NULLIF(data ->> 'nombre', '') IS NOT NULL")
                ->orderBy('created_at')->orderBy('id')->selectRaw("data ->> 'nombre' AS name")->pluck('name')->all());
        }
        foreach ($account->custom_fields ?? [] as $key => $value) {
            $values['account.fields.'.$key] = is_scalar($value) ? (string) $value : '';
        }

        $formKeys = TemplateVariables::forms($text);
        if ($formKeys !== [] && $account !== null) {
            foreach (DataForm::query()->whereIn('key', $formKeys)->where('is_active', true)->get() as $form) {
                $link = $this->formLinks->handle($form, $account->id, $message->contact_id, 'journey', null, $message->id);
                $values[$form->variable()] = IssueFormLink::url($link->token);
            }
        }

        $objectKeys = TemplateVariables::objectTypes($text);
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
            'product.price' => $this->money(81000), 'product.list_price' => $this->money(90000), 'product.promotion' => 'Promoción de ejemplo',
            'product.original_name' => 'Producto de prueba', 'delivery.conditions' => RepurchaseSettings::of($this->context->getOrFail())->deliveryFor(null) ?: 'Domicilio gratis en compras superiores a $100.000',
            'repurchase.link' => rtrim((string) config('app.url'), '/').'/r/ejemplo', 'repurchase.basket_link' => rtrim((string) config('app.url'), '/').'/r/ejemplo-canasta',
            'cross_sell.product' => 'Producto sugerido de prueba', 'pet.name' => 'Luna', 'pets.names' => 'Luna y Max',
        ];
        foreach ($variables->catalog() as $variable) {
            if ($variable['group'] === 'form') {
                $values[$variable['key']] ??= IssueFormLink::url('ejemplo');
            }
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

    /**
     * The pet's name: the pet on the last order line of the product, else the account's
     * latest pet (a record with a name and a species), as campaigns fill {{mascota}}.
     */
    private function petName(int $accountId, ?int $productId): string
    {
        $pets = DB::table('custom_records')->where('account_id', $accountId)
            ->whereRaw("jsonb_exists(data, 'especie') AND NULLIF(data ->> 'nombre', '') IS NOT NULL");
        $fromOrder = $productId === null ? null : DB::table('order_items')
            ->join('orders', fn ($join) => $join->on('orders.tenant_id', '=', 'order_items.tenant_id')->on('orders.id', '=', 'order_items.order_id'))
            ->where('orders.account_id', $accountId)
            ->where('order_items.product_id', $productId)
            ->whereNotNull('order_items.pet_record_id')
            ->orderByDesc('orders.occurred_at')
            ->value('order_items.pet_record_id');
        $name = $fromOrder !== null ? (clone $pets)->where('id', $fromOrder)->value('data->nombre') : null;

        return (string) ($name ?? $pets->orderByDesc('updated_at')->value('data->nombre') ?? '');
    }

    /** @return array<string, string> current price, list price and promotion from the tenant's connector */
    private function prices(Product $product, ?string $accountRef): array
    {
        $key = $product->getAttribute($this->connectors->productKey());
        if (! is_string($key) || $key === '') {
            return [];
        }
        try {
            $price = $this->connectors->prices()->prices([$key], $accountRef)[$key] ?? null;
        } catch (ConnectorUnavailable) {
            return [];
        }
        if ($price === null) {
            return [];
        }

        return [
            'product.price' => $this->money($price->price, $price->currency),
            'product.list_price' => $this->money($price->listPrice ?? $price->price, $price->currency),
            'product.promotion' => $price->discounted() ? ($price->promotion ?? 'Precio especial') : '',
        ];
    }

    private function money(float $amount, ?string $currency = null): string
    {
        $tenant = $this->context->getOrFail();
        $formatted = Number::currency($amount, $currency ?? $tenant->currency ?? 'COP', str_replace('-', '_', $tenant->locale ?? 'es'), floor($amount) === $amount ? 0 : 2);

        return $formatted === false ? number_format($amount, 0, ',', '.') : str_replace("\u{a0}", ' ', $formatted);
    }

    private function date(?DateTimeInterface $date): string
    {
        if ($date === null) {
            return '';
        }
        $tenant = $this->context->tenant();

        $local = Carbon::instance($date)->setTimezone($tenant->timezone ?? 'UTC');

        return $local->settings(['locale' => str_replace('-', '_', $tenant->locale ?? 'es')])->isoFormat('LL');
    }
}

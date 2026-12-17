<?php

namespace App\Domain\Communications\Templates;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Forms\Models\DataForm;

/**
 * The variables a message template can use, written as {{ name }}:
 * account, contact, product and purchase data, prices and promotions, delivery
 * conditions, repurchase links, a cross-sell suggestion, the account's custom fields
 * (account.fields.<key>) and the records linked to the account
 * (object.<object key>.<field key>, e.g. object.mascota.nombre) and the customer's
 * personal link to each active data form (form.<form key>.link).
 */
final class TemplateVariables
{
    public const PATTERN = '/{{\s*([a-z0-9_.]+)\s*}}/';

    /** Fixed variables and their labels. */
    public const BASE = [
        'account.name' => 'Nombre de la cuenta',
        'account.email' => 'Email de la cuenta',
        'account.phone' => 'Teléfono de la cuenta',
        'account.zone' => 'Zona de la cuenta',
        'contact.first_name' => 'Nombre del contacto',
        'contact.last_name' => 'Apellido del contacto',
        'contact.email' => 'Email del contacto',
        'contact.phone' => 'Teléfono del contacto',
        'product.name' => 'Producto',
        'product.brand' => 'Marca del producto',
        'product.presentation' => 'Presentación del producto',
        'product.category' => 'Categoría del producto',
        'purchase.last_date' => 'Fecha de la última compra',
        'purchase.next_date' => 'Fecha estimada de recompra',
        'purchase.habitual_brand' => 'Marca habitual',
        'purchase.habitual_presentation' => 'Presentación habitual',
        'product.price' => 'Precio actual',
        'product.list_price' => 'Precio de lista',
        'product.promotion' => 'Promoción vigente',
        'product.original_name' => 'Producto agotado que se reemplaza',
        'delivery.conditions' => 'Condiciones de domicilio',
        'repurchase.link' => 'Enlace de recompra (producto habitual)',
        'repurchase.basket_link' => 'Enlace de recompra (última canasta)',
        'cross_sell.product' => 'Producto sugerido (venta cruzada)',
    ];

    /** Earlier name kept so saved templates still render. */
    public const ALIASES = ['next_purchase_date' => 'purchase.next_date'];

    /** @var list<array{key: string, label: string, group: string}>|null */
    private ?array $catalog = null;

    /** @return list<array{key: string, label: string, group: string}> */
    public function catalog(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }
        $catalog = [];
        foreach (self::BASE as $key => $label) {
            $catalog[] = ['key' => $key, 'label' => $label, 'group' => strtok($key, '.') ?: $key];
        }
        foreach (FieldDefinition::query()->where('entity_type', 'account')->where('is_active', true)->orderBy('position')->get() as $field) {
            $catalog[] = ['key' => 'account.fields.'.$field->key, 'label' => $field->label, 'group' => 'account'];
        }
        foreach (CustomObjectType::query()->where('is_catalog', false)->orderBy('label')->get() as $type) {
            foreach ($type->fields as $field) {
                $catalog[] = ['key' => "object.{$type->key}.{$field['key']}", 'label' => $type->label.': '.$field['label'], 'group' => 'object'];
            }
        }

        foreach (DataForm::query()->where('is_active', true)->orderBy('name')->get(['key', 'name']) as $form) {
            $catalog[] = ['key' => $form->variable(), 'label' => 'Enlace al formulario: '.$form->name, 'group' => 'form'];
        }

        return $this->catalog = $catalog;
    }

    /** @return list<string> variables used in the text that do not exist for this tenant */
    public function unknown(string $text): array
    {
        $known = array_column($this->catalog(), 'key');
        preg_match_all(self::PATTERN, $text, $matches);

        return array_values(array_unique(array_filter(
            $matches[1],
            fn (string $name) => ! in_array(self::ALIASES[$name] ?? $name, $known, true),
        )));
    }

    /** @return list<string> data form keys a text refers to */
    public static function forms(string $text): array
    {
        preg_match_all('/{{\s*form\.([a-z0-9_]+)\.link\s*}}/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> object type keys a text refers to */
    public static function objectTypes(string $text): array
    {
        preg_match_all('/{{\s*object\.([a-z][a-z0-9_-]*)\./', $text, $matches);

        return array_values(array_unique($matches[1]));
    }
}

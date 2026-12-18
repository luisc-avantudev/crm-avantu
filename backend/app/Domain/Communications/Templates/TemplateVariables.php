<?php

namespace App\Domain\Communications\Templates;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Accounts\Support\Pets;
use App\Domain\Forms\Models\DataForm;

/**
 * The variables a message template can use, written as {{ name }}:
 * account, contact, product and purchase data, prices and promotions, delivery
 * conditions, repurchase links, a cross-sell suggestion, the account's custom fields
 * (account.fields.<key>) and the records linked to the account
 * (object.<object key>.<field key>, e.g. object.mascota.nombre) and the customer's
 * personal link to each active data form (form.<form key>.link).
 *
 * This is the one catalog for journeys and campaigns. Campaigns send their values
 * as CSV columns with short names ({{nombre}}, see AudienceValues); each short
 * name is an alias of a variable here, so both names work in both places.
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

    /** Only with the mascotas module: the pet the message is about, and all the account's pets. */
    public const PET = ['pet.name' => 'Nombre de la mascota', 'pets.names' => 'Nombres de todas las mascotas'];

    /**
     * Short names of the campaign CSV columns (AudienceValues::COLUMNS) => the
     * variable they hold. Meta only accepts names like these in WhatsApp templates.
     */
    public const SHORT_NAMES = [
        'nombre' => 'contact.first_name',
        'apellido' => 'contact.last_name',
        'cuenta' => 'account.name',
        'mascota' => 'pet.name',
        'mascotas' => 'pets.names',
        'producto_habitual' => 'product.name',
        'proxima_recompra' => 'purchase.next_date',
        'ultima_compra' => 'purchase.last_date',
    ];

    /** Earlier names kept so saved templates still render, plus the short names. */
    public const ALIASES = ['next_purchase_date' => 'purchase.next_date'] + self::SHORT_NAMES;

    /** @var list<array{key: string, label: string, group: string, alias: string|null}>|null */
    private ?array $catalog = null;

    /** @return list<array{key: string, label: string, group: string, alias: string|null}> each variable with its short name, if it has one */
    public function catalog(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }
        $catalog = [];
        $short = array_flip(self::SHORT_NAMES);
        foreach ([...self::BASE, ...(Pets::enabled() ? self::PET : [])] as $key => $label) {
            $catalog[] = ['key' => $key, 'label' => $label, 'group' => strtok($key, '.') ?: $key, 'alias' => $short[$key] ?? null];
        }
        foreach (FieldDefinition::query()->where('entity_type', 'account')->where('is_active', true)->orderBy('position')->get() as $field) {
            $catalog[] = ['key' => 'account.fields.'.$field->key, 'label' => $field->label, 'group' => 'account', 'alias' => null];
        }
        foreach (CustomObjectType::query()->where('is_catalog', false)->orderBy('label')->get() as $type) {
            foreach ($type->fields as $field) {
                $catalog[] = ['key' => "object.{$type->key}.{$field['key']}", 'label' => $type->label.': '.$field['label'], 'group' => 'object', 'alias' => null];
            }
        }

        foreach (DataForm::query()->where('is_active', true)->orderBy('name')->get(['key', 'name']) as $form) {
            $catalog[] = ['key' => $form->variable(), 'label' => 'Enlace al formulario: '.$form->name, 'group' => 'form', 'alias' => null];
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

    /** The variable a name stands for: itself, or the one its alias points to. */
    public static function canonical(string $name): string
    {
        return self::ALIASES[$name] ?? $name;
    }

    /** The text with every alias written as the variable it stands for. */
    public static function expand(string $text): string
    {
        return preg_replace_callback(self::PATTERN, fn (array $match): string => '{{ '.self::canonical($match[1]).' }}', $text) ?? $text;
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

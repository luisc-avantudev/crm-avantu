<?php

namespace App\Domain\Communications\Audience;

use App\Domain\Accounts\Support\Pets;

/**
 * One-click audience filters. Chips of the same group are combined with OR
 * (dog or cat owners), different groups with AND.
 */
final class QuickFilters
{
    /** Top share of accounts for "highest purchase probability". */
    public const TOP_SHARE = 0.2;

    public const CHURN_THRESHOLD = 60;

    public const INACTIVE_DAYS = 60;

    public const REPURCHASE_SOON_DAYS = 7;

    /** @var array<string, array{label: string, description: string, group: string}> */
    public const DEFINITIONS = [
        'dog_owners' => ['label' => 'Dueños de perro', 'group' => 'species',
            'description' => 'Especie principal, una mascota registrada o productos comprados de perro.'],
        'cat_owners' => ['label' => 'Dueños de gato', 'group' => 'species',
            'description' => 'Especie principal, una mascota registrada o productos comprados de gato.'],
        'puppies' => ['label' => 'Cachorros y gatitos', 'group' => 'life_stage',
            'description' => 'Tiene una mascota en etapa de vida Cachorro.'],
        'seniors' => ['label' => 'Mascotas mayores', 'group' => 'life_stage',
            'description' => 'Tiene una mascota en etapa de vida Senior.'],
        'top_probability' => ['label' => 'Mayor probabilidad de compra', 'group' => 'top_probability',
            'description' => 'El 20 % de las cuentas con compras que tienen mejor puntaje de prioridad (y, a igualdad, de probabilidad de segunda compra).'],
        'repurchase_soon' => ['label' => 'Recompra próxima', 'group' => 'repurchase',
            'description' => 'Algún producto con fecha estimada de recompra en los próximos 7 días.'],
        'repurchase_overdue' => ['label' => 'Recompra vencida', 'group' => 'repurchase',
            'description' => 'Algún producto cuya fecha estimada de recompra ya pasó sin una compra nueva.'],
        'churn_risk' => ['label' => 'Riesgo de abandono alto', 'group' => 'churn_risk',
            'description' => 'Riesgo de abandono de 60 o más.'],
        'inactive_60' => ['label' => 'Sin compra hace 60+ días', 'group' => 'inactive_60',
            'description' => 'Su última compra fue hace 60 días o más.'],
        'one_purchase' => ['label' => 'Una sola compra', 'group' => 'one_purchase',
            'description' => 'Ha comprado una sola vez: el momento de fidelizar.'],
    ];

    /** Species and life stage each chip stands for. */
    public const SPECIES = ['dog_owners' => 'Perro', 'cat_owners' => 'Gato'];

    public const LIFE_STAGES = ['puppies' => 'Cachorro', 'seniors' => 'Senior'];

    /** Groups that need the mascotas module. */
    public const PET_GROUPS = ['species', 'life_stage'];

    /** Whether the chip is available to the tenant in context. */
    public static function available(string $key): bool
    {
        return isset(self::DEFINITIONS[$key])
            && (! in_array(self::DEFINITIONS[$key]['group'], self::PET_GROUPS, true) || Pets::enabled());
    }

    /** @return list<array{key: string, label: string, description: string, group: string}> */
    public static function catalog(): array
    {
        $catalog = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            if (self::available($key)) {
                $catalog[] = ['key' => $key, ...$definition];
            }
        }

        return $catalog;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, list<string>> chosen keys by group
     */
    public static function grouped(array $keys): array
    {
        $groups = [];
        foreach ($keys as $key) {
            if (self::available($key)) {
                $groups[self::DEFINITIONS[$key]['group']][] = $key;
            }
        }

        return $groups;
    }
}

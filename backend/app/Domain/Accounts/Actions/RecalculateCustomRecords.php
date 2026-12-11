<?php

namespace App\Domain\Accounts\Actions;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\CustomRecord;

/**
 * Calculated fields are stored so segments can filter by them, but some
 * depend on today's date (a pet's age, its life stage). This runs every
 * night for the current tenant and saves only the records whose values
 * changed, quietly, so the audit log does not fill with automatic updates.
 */
final class RecalculateCustomRecords
{
    public function __construct(private readonly ResolveCalculatedFields $calculations) {}

    /** @return int records updated */
    public function handle(): int
    {
        $updated = 0;
        foreach (CustomObjectType::query()->orderBy('id')->get() as $type) {
            $fields = $type->fields ?? [];
            if (! collect($fields)->contains(fn (array $field): bool => $field['type'] === 'calculated')) {
                continue;
            }
            $type->records()->orderBy('id')->each(function (CustomRecord $record) use ($fields, &$updated): void {
                $data = $this->calculations->handle($fields, $record->data ?? []);
                if ($data != ($record->data ?? [])) {
                    $record->data = $data;
                    $record->saveQuietly();
                    $updated++;
                }
            });
        }

        return $updated;
    }
}

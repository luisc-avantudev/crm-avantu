<?php

namespace App\Domain\Forms\Actions;

use App\Domain\Accounts\Actions\ResolveCalculatedFields;
use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\AccountActivity;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Forms\Models\DataFormLink;
use App\Domain\Forms\Support\FormFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves what the customer answered straight into their account: the account data
 * asked for and the records of the form's object (new ones, or the customer's own
 * existing ones they corrected). Leaves a note on the account's timeline.
 */
final class SubmitDataForm
{
    public function __construct(private readonly ResolveCalculatedFields $calculations) {}

    /**
     * @param  array{account?: array<string, mixed>, records?: list<array{id?: int|null, data: array<string, mixed>}>}  $answers  validated with FormFields::rules
     * @return array{created: int, updated: int, account_fields: int}
     */
    public function handle(DataFormLink $link, array $answers): array
    {
        $form = $link->form;
        $account = Account::query()->findOrFail($link->account_id);
        $type = $form->objectType;
        $recordFields = array_column(FormFields::objectFields($form), 'key');
        $accountFields = array_column(FormFields::accountFields($form), 'key');

        return DB::transaction(function () use ($link, $form, $account, $type, $recordFields, $accountFields, $answers): array {
            $changed = 0;
            $custom = $account->custom_fields ?? [];
            foreach ($answers['account'] ?? [] as $key => $value) {
                if (! in_array($key, $accountFields, true) || $value === null || $value === '') {
                    continue;
                }
                if (str_starts_with($key, 'fields.')) {
                    $custom[substr($key, 7)] = $value;
                } else {
                    $account->setAttribute($key, is_string($value) ? trim($value) : $value);
                }
                $changed++;
            }
            if ($changed > 0) {
                $account->custom_fields = $custom;
                $account->save();
            }

            $created = 0;
            $updated = 0;
            if ($type !== null) {
                foreach ($answers['records'] ?? [] as $index => $answer) {
                    $data = array_intersect_key($answer['data'], array_flip($recordFields));
                    $data = array_map(fn ($value) => is_string($value) ? trim($value) : $value, $data);
                    $id = $answer['id'] ?? null;
                    if ($id !== null) {
                        $record = CustomRecord::query()->where('object_type_id', $type->id)->where('account_id', $account->id)->whereKey($id)->first();
                        if ($record === null) {
                            throw ValidationException::withMessages(["records.{$index}.id" => 'Este registro no existe.']);
                        }
                        $record->update(['data' => $this->calculations->handle($type->fields, array_merge($record->data ?? [], $data))]);
                        $updated++;
                    } else {
                        CustomRecord::query()->create([
                            'object_type_id' => $type->id,
                            'account_id' => $account->id,
                            'data' => $this->calculations->handle($type->fields, $data),
                        ]);
                        $created++;
                    }
                }
            }

            $link->forceFill([
                'submitted_at' => $link->submitted_at ?? now(),
                'submissions' => $link->submissions + 1,
            ])->save();

            $parts = [];
            if ($type !== null && $created + $updated > 0) {
                $parts[] = $type->plural_label.': '.implode(', ', array_filter([
                    $created > 0 ? $created.' '.($created === 1 ? 'registro nuevo' : 'registros nuevos') : null,
                    $updated > 0 ? $updated.' '.($updated === 1 ? 'registro corregido' : 'registros corregidos') : null,
                ]));
            }
            if ($changed > 0) {
                $parts[] = 'Datos de la cuenta actualizados: '.$changed;
            }
            AccountActivity::query()->create([
                'account_id' => $account->id,
                'type' => 'form',
                'source_key' => 'form:'.$link->id.':'.$link->submissions,
                'title' => mb_substr('Formulario respondido: '.$form->name, 0, 255),
                'description' => $parts === [] ? 'El cliente envió el formulario sin cambios.' : 'El cliente respondió. '.implode('. ', $parts).'.',
                'occurred_at' => now(),
            ]);

            return ['created' => $created, 'updated' => $updated, 'account_fields' => $changed];
        });
    }
}

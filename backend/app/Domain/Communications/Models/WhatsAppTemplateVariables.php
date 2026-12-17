<?php

namespace App\Domain\Communications\Models;

use App\Domain\Communications\Templates\TemplateVariables;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Which CRM variable fills each variable of one Meta-approved WhatsApp template
 * (Comunicaciones → Plantillas). Saved once per template and reused: a journey
 * that links the template starts from it, and a campaign that sends it fills
 * each variable from the CSV column of that CRM variable.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $phone_number_id
 * @property string $template_id Bridge/Meta template id
 * @property string $template_name
 * @property string $language
 * @property array<string, string> $variables Meta variable => CRM catalog variable
 */
class WhatsAppTemplateVariables extends Model
{
    use BelongsToTenant;

    protected $table = 'whatsapp_template_variables';

    protected $fillable = ['phone_number_id', 'template_id', 'template_name', 'language', 'variables'];

    protected function casts(): array
    {
        return ['variables' => 'array'];
    }

    /** @return array<string, string> the saved variables of a template, none if it was never linked */
    public static function of(?string $templateId): array
    {
        if ($templateId === null || $templateId === '') {
            return [];
        }

        return array_map('strval', (array) (self::query()->where('template_id', $templateId)->value('variables') ?? []));
    }

    /**
     * Saves the variables of a template, merged over what was saved before (a journey
     * may only fill some of them). Aliases are stored as the catalog variable.
     *
     * @param  array{phone_number_id: string, template_id: string, template_name: string, language: string}  $template
     * @param  array<string, string>  $variables
     */
    public static function remember(array $template, array $variables): self
    {
        $record = self::query()->firstOrNew(['template_id' => $template['template_id']]);
        $clean = array_filter(array_map(fn ($key): string => TemplateVariables::canonical(trim((string) $key)), $variables), fn (string $key): bool => $key !== '');
        $record->fill([
            'phone_number_id' => $template['phone_number_id'],
            'template_name' => $template['template_name'],
            'language' => $template['language'],
            'variables' => [...($record->variables ?? []), ...$clean],
        ])->save();

        return $record;
    }
}

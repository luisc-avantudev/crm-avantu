<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Communications\Audience\Addresses;
use App\Domain\Communications\Audience\AudienceValues;
use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\WhatsAppTemplate;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Models\WhatsAppTemplateVariables;
use App\Domain\Communications\Templates\TemplateRenderer;
use App\Domain\Communications\Templates\TemplateVariables;
use App\Domain\Tenancy\Models\Tenant;

/**
 * Approved templates an agent can answer a conversation with. Each variable comes
 * filled with the customer's data in the CRM (as saved for that template in
 * Comunicaciones → Plantillas) and the agent can change it before sending.
 */
final class ReplyTemplates
{
    private const PER_PAGE = 100;

    private const MAX_PAGES = 5;

    /** Variables with a personal link: it is issued when a reminder or campaign goes out, not to preview a reply. */
    private const LINKS = '/^(repurchase\.|form\.)/';

    public function __construct(private readonly TemplateRenderer $renderer, private readonly AudienceValues $audience) {}

    /**
     * @param  array<string, mixed>  $conversation  with its `account`
     * @return array{items: list<array<string, mixed>>, hidden: int} `hidden`: approved templates the CRM cannot send as a reply
     */
    public function for(Tenant $tenant, string $lineId, array $conversation): array
    {
        $client = BridgeClient::forSettings(BridgeSettings::of($tenant));
        $templates = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $json = $client->get('/templates', ['phone_number_id' => $lineId, 'status' => 'APPROVED', 'page' => $page, 'limit' => self::PER_PAGE, 'refresh' => 'false']);
            $rows = array_filter((array) ($json['items'] ?? $json['data'] ?? []), 'is_array');
            array_push($templates, ...array_values(array_map(WhatsAppTemplate::present(...), $rows)));
            if ($page >= (int) ($json['pages'] ?? 1)) {
                break;
            }
        }
        $approved = array_values(array_filter($templates, fn (array $template): bool => $template['status'] === 'APPROVED'));
        $usable = array_values(array_filter($approved, self::sendable(...)));

        return ['items' => $this->fill($usable, $conversation), 'hidden' => count($approved) - count($usable)];
    }

    /** @return array<string, mixed>|null the template as it is in Bridge now, or null when it cannot be sent */
    public static function find(BridgeClient $client, string $lineId, string $templateId): ?array
    {
        $json = $client->get('/templates/'.$templateId, ['phone_number_id' => $lineId]);
        $template = WhatsAppTemplate::present((array) ($json['item'] ?? $json['data'] ?? $json));

        return $template['status'] === 'APPROVED' && self::sendable($template) ? $template : null;
    }

    /**
     * The text the customer gets.
     *
     * @param  array<string, mixed>  $template
     * @param  array<string, string>  $values
     */
    public static function text(array $template, array $values): string
    {
        $parts = array_filter([$template['header']['text'], $template['body'], $template['footer']], filled(...));

        return (string) preg_replace_callback(WhatsAppTemplate::VARIABLE, fn (array $match): string => $values[$match[1]] ?? '', implode("\n\n", $parts));
    }

    /** Whether the person at this number asked not to be written on WhatsApp. */
    public static function optedOut(?string $phone): bool
    {
        $contacts = self::contacts($phone);

        return $contacts !== [] && ContactCommunicationPreference::query()->whereIn('contact_id', array_column($contacts, 'id'))
            ->where('channel', 'whatsapp')->where('consent_status', 'withdrawn')->exists();
    }

    /**
     * Files in the header, links with a variable and numbered variables ({{1}}) need
     * data this reply does not send, and Meta would reject it.
     *
     * @param  array<string, mixed>  $template
     */
    private static function sendable(array $template): bool
    {
        $text = $template['header']['text'].' '.$template['body'];

        return in_array($template['header']['format'], ['NONE', 'TEXT'], true)
            && ! str_contains((string) preg_replace(WhatsAppTemplate::VARIABLE, '', $text), '{{')
            && ! array_filter($template['buttons'], fn (array $button): bool => str_contains((string) $button['value'], '{{'));
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     * @param  array<string, mixed>  $conversation
     * @return list<array<string, mixed>>
     */
    private function fill(array $templates, array $conversation): array
    {
        $saved = WhatsAppTemplateVariables::query()->whereIn('template_id', array_column($templates, 'id'))->get()->keyBy('template_id');
        $keys = [];
        foreach ($templates as $template) {
            foreach ($template['variables'] as $name) {
                $keys[$template['id']][$name] = TemplateVariables::canonical($saved->get($template['id'])->variables[$name] ?? $name);
            }
        }
        $values = $this->values(array_values(array_unique(array_merge(...array_map(array_values(...), array_values($keys))))), $conversation);

        return array_map(fn (array $template): array => [
            'id' => $template['id'],
            'name' => $template['name'],
            'language' => $template['language'],
            'text' => implode("\n\n", array_filter([$template['header']['text'], $template['body'], $template['footer']], filled(...))),
            'variables' => array_map(fn (string $name): array => [
                'name' => $name,
                'value' => $values[$keys[$template['id']][$name]] ?? '',
                'example' => $template['examples'][$name] ?? null,
            ], $template['variables']),
        ], $templates);
    }

    /**
     * @param  list<string>  $keys  CRM variables
     * @param  array<string, mixed>  $conversation
     * @return array<string, string>
     */
    private function values(array $keys, array $conversation): array
    {
        $keys = array_values(array_filter($keys, fn (string $key): bool => preg_match(self::LINKS, $key) !== 1));
        $name = (string) $conversation['contact_name'];
        $account = $conversation['account'] ?? null;
        if ($keys === [] || $account === null) {
            // Not a customer in the CRM yet: only the name they use on WhatsApp is known.
            return ['contact.first_name' => $name, 'account.name' => $name];
        }
        $contacts = array_filter(self::contacts($conversation['contact_phone']), fn (Contact $contact): bool => $contact->account_id === $account['id']);
        $contact = array_values($contacts)[0] ?? Contact::query()->where('account_id', $account['id'])->orderByDesc('is_primary')->orderBy('id')->first();
        $message = new CommunicationMessage(['account_id' => $account['id'], 'contact_id' => $contact?->id, 'metadata' => []]);
        $values = $this->renderer->valuesFor($message, array_map(fn (string $key): string => "{{ {$key} }}", $keys));

        // Pets, usual product and purchase dates, as campaigns fill them.
        $row = $this->audience->for([['account_id' => $account['id'], 'account_name' => $account['name'], 'contact_id' => $contact->id ?? 0, 'contact_name' => $name, 'address' => '']])[0];
        foreach ($row as $short => $value) {
            $key = TemplateVariables::canonical($short);
            $values[$key] = filled($values[$key] ?? null) ? $values[$key] : $value;
        }

        return array_map(fn (string $value): string => WhatsAppTemplate::parameter($value), $values);
    }

    /** @return list<Contact> the contacts with this number, however it was typed */
    private static function contacts(?string $phone): array
    {
        $phone = Addresses::phone($phone);

        return $phone === null ? [] : array_values(Contact::query()->whereRaw("right(regexp_replace(phone, '\\D', '', 'g'), 10) = ?", [substr($phone, -10)])
            ->orderBy('id')->get()->filter(fn (Contact $contact): bool => Addresses::phone($contact->phone) === $phone)->all());
    }
}

<?php

namespace App\Domain\Communications\Bridge;

/**
 * WhatsApp (Meta) templates as the CRM shows and edits them. Bridge returns
 * Meta's shape (components HEADER, BODY, FOOTER, BUTTONS); the CRM works with
 * a flat form and builds the components back. Variables are named
 * ({{nombre}}) and each needs an example, which Meta asks for in its review.
 */
final class WhatsAppTemplate
{
    public const CATEGORIES = ['MARKETING', 'UTILITY'];

    public const HEADER_FORMATS = ['NONE', 'TEXT', 'IMAGE', 'VIDEO', 'DOCUMENT'];

    public const BUTTON_TYPES = ['QUICK_REPLY', 'URL', 'PHONE_NUMBER'];

    /** Named variables as Meta accepts them: lowercase letters, digits and underscores. */
    public const VARIABLE = '/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/';

    /** @return list<string> variable names in order of appearance, without repeats */
    public static function variables(string $text): array
    {
        preg_match_all(self::VARIABLE, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Meta components from the CRM form.
     *
     * @param  array<string, mixed>  $form  validated BridgeTemplateRequest data
     * @return list<array<string, mixed>>
     */
    public static function components(array $form): array
    {
        $examples = (array) ($form['examples'] ?? []);
        $named = fn (string $text) => array_map(
            fn (string $name) => ['param_name' => $name, 'example' => (string) ($examples[$name] ?? '')],
            self::variables($text),
        );
        $components = [];

        $header = (array) ($form['header'] ?? []);
        $format = strtoupper((string) ($header['format'] ?? 'NONE'));
        if ($format === 'TEXT') {
            $text = (string) $header['text'];
            $component = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $text];
            if (($params = $named($text)) !== []) {
                $component['example'] = ['header_text_named_params' => $params];
            }
            $components[] = $component;
        } elseif ($format !== 'NONE') {
            $components[] = ['type' => 'HEADER', 'format' => $format, 'example' => ['header_handle' => [(string) $header['handle']]]];
        }

        $body = (string) $form['body'];
        $component = ['type' => 'BODY', 'text' => $body];
        if (($params = $named($body)) !== []) {
            $component['example'] = ['body_text_named_params' => $params];
        }
        $components[] = $component;

        if (filled($form['footer'] ?? null)) {
            $components[] = ['type' => 'FOOTER', 'text' => (string) $form['footer']];
        }

        $buttons = array_values(array_map(fn (array $button) => match ($button['type']) {
            'URL' => ['type' => 'URL', 'text' => $button['text'], 'url' => $button['value']],
            'PHONE_NUMBER' => ['type' => 'PHONE_NUMBER', 'text' => $button['text'], 'phone_number' => $button['value']],
            default => ['type' => 'QUICK_REPLY', 'text' => $button['text']],
        }, (array) ($form['buttons'] ?? [])));
        if ($buttons !== []) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];
        }

        return $components;
    }

    /**
     * A template from Bridge, flattened for the CRM screen. Unknown shapes
     * degrade to empty fields instead of failing.
     *
     * @param  array<mixed>  $item
     * @return array<string, mixed>
     */
    public static function present(array $item): array
    {
        $components = array_values(array_filter((array) ($item['components'] ?? []), 'is_array'));
        $find = function (string $type) use ($components): ?array {
            foreach ($components as $component) {
                if (strtoupper((string) ($component['type'] ?? '')) === $type) {
                    return $component;
                }
            }

            return null;
        };
        $header = $find('HEADER');
        $body = (string) ($find('BODY')['text'] ?? '');
        $examples = [];
        foreach ([$header, $find('BODY')] as $component) {
            $example = (array) ($component['example'] ?? []);
            foreach ((array) ($example['header_text_named_params'] ?? $example['body_text_named_params'] ?? []) as $param) {
                if (is_array($param) && isset($param['param_name'])) {
                    $examples[(string) $param['param_name']] = (string) ($param['example'] ?? '');
                }
            }
        }

        return [
            'id' => (string) ($item['id'] ?? $item['template_id'] ?? ''),
            'name' => (string) ($item['name'] ?? ''),
            'language' => (string) ($item['language'] ?? ''),
            'category' => strtoupper((string) ($item['category'] ?? '')),
            'status' => strtoupper((string) ($item['status'] ?? 'PENDING')),
            // Bridge sends "NONE" when there is no rejection.
            'rejected_reason' => in_array($reason = self::text($item['rejected_reason'] ?? $item['rejection_reason'] ?? null), [null, 'NONE'], true) ? null : $reason,
            'header' => $header === null ? ['format' => 'NONE', 'text' => null] : [
                'format' => strtoupper((string) ($header['format'] ?? 'TEXT')),
                'text' => self::text($header['text'] ?? null),
            ],
            'body' => $body,
            'footer' => self::text($find('FOOTER')['text'] ?? null),
            'buttons' => array_values(array_map(fn (array $button) => [
                'type' => strtoupper((string) ($button['type'] ?? 'QUICK_REPLY')),
                'text' => (string) ($button['text'] ?? ''),
                'value' => self::text($button['url'] ?? $button['phone_number'] ?? null),
            ], array_filter((array) ($find('BUTTONS')['buttons'] ?? []), 'is_array'))),
            'variables' => self::variables(((string) ($header['text'] ?? '')).' '.$body),
            'examples' => $examples,
        ];
    }

    /**
     * A Bridge/Meta background job (create, edit, delete, sync), without internals.
     *
     * @param  array<mixed>  $item
     * @return array{id: string, status: string, error: string|null, template_id: string|null}
     */
    public static function job(array $item): array
    {
        $error = $item['error'] ?? $item['last_error'] ?? null;

        return [
            'id' => (string) ($item['id'] ?? ''),
            'status' => strtolower((string) ($item['status'] ?? 'queued')),
            'error' => is_array($error) ? self::text($error['message'] ?? null) : self::text($error),
            'template_id' => self::text($item['result']['id'] ?? $item['result']['template_id'] ?? $item['template_id'] ?? null),
        ];
    }

    /** A variable's text as Meta accepts it: one line, without long runs of spaces. */
    public static function parameter(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}

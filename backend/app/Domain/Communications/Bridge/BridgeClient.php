<?php

namespace App\Domain\Communications\Bridge;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Client for Bridge (Avantu Integration Hub) API v1, with one tenant's API key.
 * The key identifies the client: Bridge only returns and creates that client's
 * resources. See docs/integrations/bridge.md.
 *
 * GET requests are retried on connection errors and 5xx. Every request waits
 * and retries on 429, which Bridge sends before doing anything. Other writes
 * are never retried, so a timeout cannot create a profile twice.
 */
final class BridgeClient
{
    /** Waits (seconds) before each retry when Bridge sends no Retry-After. */
    private const BACKOFF = [1, 3, 8];

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly int $timeout = 20,
        private readonly bool $retries = true,
    ) {}

    /** The same connection with one short try, for data the CRM can do without. */
    public function once(int $timeout): self
    {
        return new self($this->apiKey, $this->baseUrl, $timeout, false);
    }

    public static function forKey(string $apiKey): self
    {
        return new self($apiKey, rtrim((string) config('services.bridge.base_url'), '/'), (int) config('services.bridge.timeout', 20));
    }

    public static function forSettings(BridgeSettings $settings): self
    {
        if ($settings->apiKey === null) {
            throw new BridgeError('Primero conecta la empresa con Bridge.', 422);
        }

        return self::forKey($settings->apiKey);
    }

    /**
     * @param  array<string, scalar|null>  $query
     * @return array<mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, ['query' => array_filter($query, fn ($value) => $value !== null && $value !== '')]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return array<mixed>
     */
    public function post(string $path, array $body = [], array $headers = []): array
    {
        return $this->request('POST', $path, ['json' => (object) $body, ...($headers === [] ? [] : ['headers' => $headers])]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    public function patch(string $path, array $body): array
    {
        return $this->request('PATCH', $path, ['json' => (object) $body]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    public function put(string $path, array $body): array
    {
        return $this->request('PUT', $path, ['json' => (object) $body]);
    }

    /**
     * @param  array<string, scalar|null>  $query
     * @return array<mixed>
     */
    public function delete(string $path, array $query = []): array
    {
        return $this->request('DELETE', $path, ['query' => array_filter($query, fn ($value) => $value !== null && $value !== '')]);
    }

    /**
     * Multipart upload of one file plus plain fields.
     *
     * @param  array<string, string>  $fields
     * @return array<mixed>
     */
    public function upload(string $path, array $fields, string $contents, string $filename): array
    {
        $multipart = [['name' => 'file', 'contents' => $contents, 'filename' => $filename]];
        foreach ($fields as $name => $value) {
            $multipart[] = ['name' => $name, 'contents' => $value];
        }

        return $this->request('POST', $path, ['multipart' => $multipart]);
    }

    /**
     * Lines (WhatsApp numbers) this key may use, normalized because the API
     * does not document their shape.
     *
     * @return list<array{id: string, phone: string|null, name: string|null, calls_enabled: bool}>
     */
    public function numbers(): array
    {
        $json = $this->get('/numbers');
        $rows = $json['items'] ?? $json['data'] ?? (array_is_list($json) ? $json : []);

        return array_values(array_map(fn (array $row) => [
            'id' => (string) ($row['phone_number_id'] ?? $row['id'] ?? ''),
            'phone' => self::text($row['display_phone_number'] ?? $row['phone_number'] ?? $row['phone'] ?? null),
            'name' => self::text($row['verified_name'] ?? $row['name'] ?? $row['label'] ?? null),
            'calls_enabled' => (bool) ($row['crm_calls_enabled'] ?? false),
        ], array_filter(is_array($rows) ? $rows : [], 'is_array')));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $options): array
    {
        $retries = $this->retries && $method === 'GET' ? self::BACKOFF : [];
        $throttles = $this->retries ? self::BACKOFF : [];
        while (true) {
            try {
                $response = Http::withToken($this->apiKey)->acceptJson()->timeout($this->timeout)
                    ->send($method, $this->baseUrl.'/api/v1'.$path, $options);
            } catch (Throwable $error) {
                if ($retries !== []) {
                    Sleep::for(array_shift($retries))->seconds();

                    continue;
                }
                throw new BridgeError('Bridge no respondió. Intenta de nuevo en unos minutos.', 502, previous: $error);
            }
            if ($response->status() === 429 && $throttles !== []) {
                $pause = array_shift($throttles);
                $asked = $response->header('Retry-After');
                Sleep::for(is_numeric($asked) ? min(60, max(1, (int) $asked)) : $pause)->seconds();

                continue;
            }
            if ($response->serverError() && $retries !== []) {
                Sleep::for(array_shift($retries))->seconds();

                continue;
            }

            return $this->decode($response, $path);
        }
    }

    /** @return array<mixed> */
    private function decode(Response $response, string $path): array
    {
        if ($response->successful()) {
            $json = $response->json();

            return is_array($json) ? $json : [];
        }
        $detail = self::detail($response);
        [$status, $message] = match (true) {
            $response->status() === 401 => [422, 'Bridge rechazó la clave API. Revisa que esté completa y activa.'],
            $response->status() === 403 && str_starts_with($path, '/email-profiles') => [422, 'La clave de Bridge de esta empresa no tiene los permisos de Mailrelay (email-profiles:read, email-profiles:write y campaigns:write). Pide al administrador de la plataforma que los agregue en Bridge.'],
            $response->status() === 403 && str_starts_with($path, '/email-tracking-settings') => [422, 'La clave de Bridge de esta empresa no tiene los permisos de seguimiento (email-tracking:read y email-tracking:write). Pide al administrador de la plataforma que los agregue en Bridge.'],
            $response->status() === 403 && str_starts_with($path, '/transactional-emails') => [422, 'La clave de Bridge de esta empresa no tiene los permisos de correo individual (transactional-emails:send y transactional-emails:read). Pide al administrador de la plataforma que los agregue en Bridge.'],
            $response->status() === 404 && $path === '/transactional-emails' => [404, 'Bridge no encontró activo el remitente por defecto. Revísalo en Comunicaciones → Configuración → Bridge y remitentes.'],
            $response->status() === 403 && str_starts_with($path, '/email-marketing-exclusions') => [422, 'La clave de Bridge de esta empresa no tiene el permiso de bajas (email-exclusions:write). Pide al administrador de la plataforma que lo agregue en Bridge.'],
            $response->status() === 403 => [422, 'La clave de Bridge no tiene permiso para esta operación.'.self::suffix($detail)],
            $response->status() === 404 => [404, 'Bridge no encontró el recurso solicitado.'],
            $response->status() === 409 => [409, 'Bridge no permite esta operación en el estado actual.'.self::suffix($detail)],
            $response->status() === 422 => [422, 'Bridge rechazó los datos.'.self::suffix($detail)],
            $response->status() === 413 && $path === '/media' => [422, 'El archivo es demasiado grande para Bridge.'],
            $response->status() === 413 => [422, 'El contenido es demasiado grande para Bridge: el correo admite 60 KB de diseño y 960 KB de imágenes.'],
            $response->status() === 429 => [503, 'Bridge está recibiendo demasiadas solicitudes. Intenta en un momento.'],
            default => [502, "Bridge respondió {$response->status()} en {$path}."],
        };

        throw new BridgeError($message, $status, $response->status() === 422 ? self::errors($response) : []);
    }

    private static function detail(Response $response): ?string
    {
        $json = $response->json();
        if (! is_array($json)) {
            return null;
        }
        $message = $json['message'] ?? $json['error']['message'] ?? $json['error'] ?? null;

        return is_string($message) && $message !== '' ? mb_substr($message, 0, 300) : null;
    }

    private static function suffix(?string $detail): string
    {
        return $detail === null ? '' : " ({$detail})";
    }

    /** @return array<string, list<string>> */
    private static function errors(Response $response): array
    {
        $errors = $response->json('errors');
        if (! is_array($errors)) {
            return [];
        }
        $result = [];
        foreach ($errors as $field => $messages) {
            // Recipient imports report rows: [{row, message}] (rows count the header).
            if (is_int($field) && is_array($messages) && isset($messages['message'])) {
                if (count($result['rows'] ?? []) < 20) {
                    $result['rows'][] = 'Fila '.(is_scalar($messages['row'] ?? null) ? $messages['row'] : '?').': '.mb_substr((string) $messages['message'], 0, 200);
                }

                continue;
            }
            if (is_string($field)) {
                $result[$field] = array_values(array_map('strval', array_filter((array) $messages, 'is_scalar')));
            }
        }

        return $result;
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}

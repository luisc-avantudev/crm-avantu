<?php

namespace App\Domain\Integrations\Esuite;

use App\Domain\Integrations\Support\ConnectorUnavailable;
use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Read-only client for ESuite GetData API, the ERP of Holanda Pets (called
 * "eholding" in the autopay code). See docs/integrations/esuite.md.
 *
 * Every request carries both the API key (X-API-Key) and a bearer token from
 * POST /api/v1/auth/login. The token is cached and reused; on a 401 it is
 * dropped, asked again and the request is retried once.
 *
 * The CRM only reads from eSuite: this client exposes GET and nothing else.
 * The only other call is the login itself.
 */
final class EsuiteClient
{
    /** Times eSuite answered 429 (too many requests) to this client. */
    public int $throttled = 0;

    /** Waits (seconds) before each retry after a 429 when eSuite sends no Retry-After. */
    private const BACKOFF = [2, 5, 15, 30, 60];

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $username,
        private readonly string $password,
        private readonly int $timeout = 8,
    ) {}

    public static function fromConfig(EsuiteConfig $config): self
    {
        return new self($config->baseUrl, $config->apiKey, $config->username, $config->password, $config->timeout);
    }

    /**
     * GET {base}/api/v1{path}. Returns null on 404.
     *
     * @param  array<string, scalar|null>  $query
     * @return array<mixed>|null
     */
    public function get(string $path, array $query = []): ?array
    {
        $query = array_filter($query, fn ($value) => $value !== null && $value !== '');
        $response = $this->send($path, $query);
        if ($response->status() === 401) {
            $this->forgetToken();
            $response = $this->send($path, $query);
        }
        // Rate limit: wait what eSuite asks (or a growing pause) and try again before giving up.
        foreach (self::BACKOFF as $pause) {
            if ($response->status() !== 429) {
                break;
            }
            $this->throttled++;
            $asked = $response->header('Retry-After');
            Sleep::for(is_numeric($asked) ? min(120, max(1, (int) $asked)) : $pause)->seconds();
            $response = $this->send($path, $query);
        }
        if ($response->status() === 404) {
            return null;
        }
        if ($response->failed()) {
            throw new ConnectorUnavailable("eSuite respondió {$response->status()} en {$path}.");
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new ConnectorUnavailable("eSuite respondió sin JSON en {$path}.");
        }

        return $json;
    }

    /**
     * Walks a paginated listing ({page, per_page, has_next, data}) and yields
     * one page of rows at a time.
     *
     * @param  array<string, scalar|null>  $query
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function pages(string $path, array $query = [], int $perPage = 500, int $maxPages = 10_000): Generator
    {
        for ($page = 1; $page <= $maxPages; $page++) {
            $json = $this->get($path, [...$query, 'page' => $page, 'per_page' => $perPage]) ?? [];
            $rows = array_values(array_filter((array) ($json['data'] ?? []), 'is_array'));
            if ($rows !== []) {
                yield $rows;
            }
            if (! ($json['has_next'] ?? false) || $rows === []) {
                return;
            }
        }
    }

    /** @param array<string, scalar|null> $query */
    private function send(string $path, array $query): Response
    {
        try {
            return Http::withHeaders(['X-API-Key' => $this->apiKey])
                ->withToken($this->token())
                ->acceptJson()
                ->timeout($this->timeout)
                ->get($this->url($path), $query);
        } catch (ConnectorUnavailable $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new ConnectorUnavailable('eSuite no respondió: '.$error->getMessage(), 0, $error);
        }
    }

    private function token(): string
    {
        $cached = Cache::get($this->tokenKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        try {
            $response = Http::asForm()->acceptJson()->timeout($this->timeout)
                ->post($this->url('/auth/login'), ['username' => $this->username, 'password' => $this->password]);
        } catch (Throwable $error) {
            throw new ConnectorUnavailable('eSuite no respondió al iniciar sesión: '.$error->getMessage(), 0, $error);
        }
        $token = $response->json('access_token');
        if ($response->failed() || ! is_string($token) || $token === '') {
            throw new ConnectorUnavailable("eSuite rechazó el inicio de sesión ({$response->status()}). Revisa usuario, contraseña y API key.");
        }
        // Same as the autopay: keep it for expires_in minus a minute, at least a minute.
        $ttl = is_numeric($response->json('expires_in')) ? max(60, (int) $response->json('expires_in') - 60) : 1800;
        Cache::put($this->tokenKey(), $token, $ttl);

        return $token;
    }

    private function forgetToken(): void
    {
        Cache::forget($this->tokenKey());
    }

    private function tokenKey(): string
    {
        return 'esuite:token:'.sha1($this->baseUrl.'|'.$this->username.'|'.$this->apiKey);
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/api/v1/'.ltrim($path, '/');
    }
}

<?php

namespace App\Domain\Demo\Actions;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * In-memory stand-in for eSuite's GetData API, answering the same paths and
 * shapes the real one does (see docs/integrations/esuite.md), so the demo data
 * goes through EsuiteClient and SyncFromEsuite unchanged. Used only by
 * LoadPurchaseDemo, through Http::fake, for one process.
 */
final class DemoEsuiteApi
{
    /** @var array<int, array<string, mixed>> invoice id → invoice */
    public array $invoices = [];

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $providers
     */
    public function __construct(private readonly array $items, private readonly array $providers) {}

    public function respond(HttpRequest $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return match (true) {
            $path === '/api/v1/auth/login' => Http::response(['access_token' => 'demo-token', 'token_type' => 'bearer', 'expires_in' => 3600]),
            $path === '/api/v1/items' => Http::response($this->page($this->items, $query)),
            $path === '/api/v1/providers' => Http::response($this->page($this->providers, $query)),
            $path === '/api/v1/invoices/' && isset($this->invoices[(int) ($query['id'] ?? 0)]) => Http::response($this->invoices[(int) $query['id']]),
            default => Http::response(['detail' => 'No encontrado'], 404),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<mixed>  $query
     * @return array<string, mixed>
     */
    private function page(array $rows, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, (int) ($query['per_page'] ?? 500));
        $pages = max(1, (int) ceil(count($rows) / $perPage));

        return [
            'page' => $page, 'per_page' => $perPage, 'total_pages' => $pages,
            'has_next' => $page < $pages, 'has_prev' => $page > 1,
            'data' => array_slice($rows, ($page - 1) * $perPage, $perPage),
        ];
    }
}

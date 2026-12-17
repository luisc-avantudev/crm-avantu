<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Accounts\Support\Pets;
use App\Domain\Communications\Audience\AudienceCsv;
use App\Domain\Communications\Audience\AudienceResult;
use App\Domain\Communications\Audience\AudienceValues;
use App\Domain\Communications\Audience\BuildAudience;
use App\Domain\Communications\Audience\QuickFilters;
use App\Domain\Communications\Campaigns\SaveCampaign;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Http\Requests\AudienceRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Campaign audiences: the filters available, a preview with counts, exclusion
 * reasons and a page of recipients, and the recipients CSV that goes to Bridge.
 *
 * @tags Comunicaciones
 */
class AudienceController extends Controller
{
    use GuardsCommunications;

    /** Recipients Bridge imports per campaign by default. */
    public const BRIDGE_LIMIT = SaveCampaign::BRIDGE_LIMIT;

    private const SAMPLE_SIZE = 25;

    /** Quick filters and the values the custom filters can take. */
    public function options(): JsonResponse
    {
        $this->guard();

        $pets = Pets::enabled();
        $species = ! $pets ? collect() : DB::query()->fromSub(
            DB::table('products')->selectRaw('initcap(lower(tag)) AS value')
                ->crossJoin(DB::raw("jsonb_array_elements_text(CASE WHEN jsonb_typeof(products.attributes -> 'species') = 'array' THEN products.attributes -> 'species' ELSE '[]'::jsonb END) AS tag"))
                ->union(DB::table('custom_records')->selectRaw("data ->> 'especie' AS value")->whereRaw("NULLIF(data ->> 'especie', '') IS NOT NULL")),
            'species',
        )->distinct()->orderBy('value')->limit(100)->pluck('value');
        $stages = ! $pets ? collect() : DB::table('custom_records')->selectRaw("data ->> 'etapa_vida' AS value")
            ->whereRaw("NULLIF(data ->> 'etapa_vida', '') IS NOT NULL")
            ->distinct()->orderBy('value')->limit(50)->pluck('value');
        $categories = DB::table('products')->whereNotNull('category')->where('category', '!=', '')
            ->distinct()->orderBy('category')->limit(500)->pluck('category');
        $brands = DB::table('products')->whereNotNull('brand')->where('brand', '!=', '')
            ->distinct()->orderBy('brand')->limit(500)->pluck('brand');
        $segments = DB::table('segments')->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return response()->json(['data' => [
            /** Whether the tenant has the mascotas module (species, life stage, {{mascota}}). */
            'pets' => $pets,
            'quick' => QuickFilters::catalog(),
            'species' => $species->values(),
            'life_stages' => $stages->values(),
            'categories' => $categories->values(),
            'brands' => $brands->values(),
            'segments' => $segments,
            'reasons' => AudienceResult::REASONS,
            'columns' => AudienceValues::columns(),
            'bridge_limit' => self::BRIDGE_LIMIT,
        ]]);
    }

    /** Counts, exclusion reasons and one page of recipients with their personal values. */
    public function preview(AudienceRequest $request, BuildAudience $build, AudienceValues $values): JsonResponse
    {
        $this->guard();
        $result = $build->handle($request->filters());
        $total = count($result->recipients);
        $lastPage = max(1, (int) ceil($total / self::SAMPLE_SIZE));
        $page = min((int) $request->integer('page', 1), $lastPage);
        $rows = array_slice($result->recipients, ($page - 1) * self::SAMPLE_SIZE, self::SAMPLE_SIZE);
        $sample = array_map(fn (array $row, array $rowValues): array => [...$row, 'values' => $rowValues], $rows, $values->for($rows));

        return response()->json(['data' => [
            'channel' => $result->channel,
            'matched' => $result->matched,
            'recipients' => $total,
            'holdout' => count($result->holdout),
            'excluded' => $result->excluded,
            'excluded_total' => $result->excludedTotal(),
            'bridge_limit' => self::BRIDGE_LIMIT,
            'sample' => $sample,
        ], 'meta' => ['page' => $page, 'per_page' => self::SAMPLE_SIZE, 'total' => $total, 'last_page' => $lastPage]]);
    }

    /** The recipients file, as Bridge imports it. Personal data: needs the manage permission. */
    public function csv(AudienceRequest $request, BuildAudience $build, AudienceCsv $csv): Response
    {
        $this->guard(manage: true);
        $result = $build->handle($request->filters());
        $name = 'poblacion-'.$result->channel.'-'.now()->format('Ymd-His').'.csv';

        return response($csv->build($result), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Audience-Recipients' => (string) count($result->recipients),
            'Cache-Control' => 'no-store',
        ]);
    }
}

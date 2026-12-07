<?php

namespace App\Domain\Analytics\Http\Controllers;

use App\Domain\Analytics\Actions\AnalyticsQueries;
use App\Domain\Analytics\Actions\BuildIncrementalReport;
use App\Domain\Analytics\Actions\RefreshAnalytics;
use App\Domain\Analytics\Http\Concerns\GuardsAnalytics;
use App\Domain\Analytics\Http\Requests\AnalyticsPeriodRequest;
use App\Domain\Analytics\Http\Requests\UpdateAnalyticsSettingsRequest;
use App\Domain\Analytics\Support\AnalyticsExport;
use App\Domain\Analytics\Support\AnalyticsSettings;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Analytics and measurement (phase 7): monthly metrics with comparisons,
 * cohorts, segment transitions and the incremental result of the reminders
 * against their control groups. Reads precalculated tables; see RefreshAnalytics.
 *
 * @tags Analítica
 */
class AnalyticsController extends Controller
{
    use GuardsAnalytics;

    public const DATASETS = ['monthly', 'cohorts', 'transitions', 'report'];

    public function __construct(private readonly AnalyticsQueries $queries) {}

    /** Monthly metrics and reminder funnel, each month with the previous month and the same month a year earlier. */
    public function monthly(AnalyticsPeriodRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->queries->monthly($request->from(), $request->to()), 'refreshed_at' => $this->queries->refreshedAt()]);
    }

    /** Retention by month of first purchase. */
    public function cohorts(AnalyticsPeriodRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->queries->cohorts($request->from(), $request->to()), 'refreshed_at' => $this->queries->refreshedAt()]);
    }

    /** Segment transition matrix over the period. */
    public function transitions(AnalyticsPeriodRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->queries->transitions($request->from(), $request->to()), 'refreshed_at' => $this->queries->refreshedAt()]);
    }

    /** Incremental result of each journey's reminders against its control group. */
    public function report(AnalyticsPeriodRequest $request, BuildIncrementalReport $report): JsonResponse
    {
        return response()->json(['data' => $report->handle($request->from(), $request->to())]);
    }

    /** CSV of a dataset for the period (UTF-8 with BOM, semicolon separated, opens in Excel). */
    public function export(AnalyticsPeriodRequest $request, string $dataset, AnalyticsExport $export): StreamedResponse
    {
        abort_unless(in_array($dataset, self::DATASETS, true), 404);

        return $export->download($dataset, $request->from(), $request->to());
    }

    /** Rebuilds the analytics now (it also runs every night at 02:30). */
    public function refresh(RefreshAnalytics $refresh): JsonResponse
    {
        $this->guard(manage: true);
        $refresh->handle();

        return response()->json(['message' => 'Analítica actualizada.', 'refreshed_at' => $this->queries->refreshedAt()]);
    }

    public function settings(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => AnalyticsSettings::of($context->getOrFail())->toArray()]);
    }

    public function updateSettings(UpdateAnalyticsSettingsRequest $request, TenantContext $context): JsonResponse
    {
        $settings = AnalyticsSettings::fromArray($request->validated());
        $tenant = $context->getOrFail();
        $tenant->settings = [...($tenant->settings ?? []), 'analytics' => $settings->toArray()];
        $tenant->save();

        return response()->json(['data' => $settings->toArray()]);
    }
}

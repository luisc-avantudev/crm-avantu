<?php

namespace App\Domain\Sales\Http\Controllers;

use App\Domain\Sales\Actions\BuildSalesReport;
use App\Domain\Sales\Http\Requests\SalesReportRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * B2B report: funnel, win rate, sales cycle and the month's forecast per advisor.
 *
 * @tags Ventas B2B
 */
class SalesReportController extends Controller
{
    public function __invoke(SalesReportRequest $request, BuildSalesReport $report): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['data' => $report->handle($request->from(), $request->to(), $request->month(), $data['pipeline_id'] ?? null, $data['owner_id'] ?? null)]);
    }
}

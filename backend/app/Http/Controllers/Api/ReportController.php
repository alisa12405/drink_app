<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Report\AbComparisonReportRequest;
use App\Http\Requests\Report\RecommendationLogsFilterRequest;
use App\Http\Requests\Report\ReportFilterRequest;
use App\Models\RecommendationLog;
use App\Services\Report\AiAnalyticsReportService;
use App\Services\Report\BusinessReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(
        private readonly BusinessReportService $businessReports,
        private readonly AiAnalyticsReportService $aiReports,
    ) {}

    public function overview(ReportFilterRequest $request): JsonResponse
    {
        return response()->json($this->businessReports->overview($request->validated()));
    }

    public function peakHours(ReportFilterRequest $request): JsonResponse
    {
        return response()->json($this->businessReports->peakHours($request->validated()));
    }

    public function weatherCorrelation(ReportFilterRequest $request): JsonResponse
    {
        return response()->json($this->businessReports->weatherCorrelation($request->validated()));
    }

    public function bestSellingDrinks(ReportFilterRequest $request): JsonResponse
    {
        return response()->json($this->businessReports->bestSellingDrinks($request->validated()));
    }

    public function export(ReportFilterRequest $request): StreamedResponse
    {
        return $this->businessReports->exportSalesCsv($request->validated());
    }

    public function recommendationEffectiveness(ReportFilterRequest $request): JsonResponse
    {
        return response()->json($this->aiReports->recommendationEffectiveness($request->validated()));
    }

    public function abComparison(AbComparisonReportRequest $request): JsonResponse
    {
        return response()->json($this->aiReports->abComparison($request->validated()));
    }

    public function recommendationLogs(RecommendationLogsFilterRequest $request): JsonResponse
    {
        return response()->json($this->aiReports->listRecommendationLogs($request->validated()));
    }

    public function showRecommendationLog(RecommendationLog $log, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'window_hours' => ['nullable', 'integer', 'between:1,720'],
        ]);

        $windowHours = (int) ($validated['window_hours'] ?? 24);

        return response()->json($this->aiReports->inspectRecommendationLog($log, $windowHours));
    }
}

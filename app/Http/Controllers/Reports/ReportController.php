<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Services\Reports\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(private readonly ReportService $service) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $this->validatePeriod($request);

        return response()->json([
            'success' => true,
            'message' => 'Reports retrieved successfully.',
            'data' => $this->service->build($filters['from'], $filters['to']),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->validateExport($request);
        $report = $filters['report'];
        $filename = sprintf('%s-%s-to-%s.csv', $report, $filters['from'], $filters['to']);

        return response()->streamDownload(function () use ($report, $filters): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, $this->service->exportHeaders($report));
            foreach ($this->service->export($report, $filters['from'], $filters['to']) as $row) {
                fputcsv($stream, array_map(function (mixed $value): mixed {
                    if (! is_string($value) || ! preg_match('/^\s*[=+\-@]/', $value)) {
                        return $value;
                    }

                    return "'".$value;
                }, $row));
            }
            fclose($stream);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function data(Request $request): JsonResponse
    {
        $filters = $this->validateExport($request);
        $report = $filters['report'];

        return response()->json([
            'success' => true,
            'message' => 'Report data retrieved successfully.',
            'data' => [
                'report' => $report,
                'period' => [
                    'from' => $filters['from'],
                    'to' => $filters['to'],
                ],
                'headers' => $this->service->exportHeaders($report),
                'rows' => $this->service->export($report, $filters['from'], $filters['to']),
            ],
        ]);
    }

    private function validateExport(Request $request): array
    {
        return $this->validatePeriod($request) + $request->validate([
            'report' => ['required', 'in:sales,purchases,returns,inventory'],
        ]);
    }

    private function validatePeriod(Request $request): array
    {
        return $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);
    }
}

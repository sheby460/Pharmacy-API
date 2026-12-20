<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\Dashboard\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboardService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['sometimes', 'integer', 'in:7,30,90'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Dashboard retrieved successfully.',
            'data' => $this->dashboardService->getOverview(
                (int) ($validated['days'] ?? 7),
            ),
        ]);
    }
}

<?php

namespace STS\Http\Controllers\Api\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use STS\Http\Controllers\Controller;
use STS\Services\IncomeReportService;

class IncomeReportController extends Controller
{
    /**
     * GET /api/admin/income-report - platform income by line for a date range.
     */
    public function show(Request $request, IncomeReportService $report): JsonResponse
    {
        $validated = $request->validate([
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
        ]);

        return response()->json($report->build($validated['from'], $validated['to']));
    }
}

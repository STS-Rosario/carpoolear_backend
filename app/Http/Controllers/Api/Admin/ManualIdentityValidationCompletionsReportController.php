<?php

namespace STS\Http\Controllers\Api\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use STS\Http\Controllers\Controller;
use STS\Services\ManualIdentityValidationCompletionsReportService;

class ManualIdentityValidationCompletionsReportController extends Controller
{
    /**
     * GET /api/admin/manual-identity-validation-completions-report
     */
    public function show(Request $request, ManualIdentityValidationCompletionsReportService $report): JsonResponse
    {
        $validated = $request->validate([
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
        ]);

        return response()->json($report->build($validated['from'], $validated['to']));
    }
}

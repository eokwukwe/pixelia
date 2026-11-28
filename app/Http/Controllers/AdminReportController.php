<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdminReportRequest;
use App\Http\Resources\AdminReportRowResource;
use App\Services\AdminReportService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class AdminReportController extends Controller
{
    public function index(
        AdminReportRequest $request,
        AdminReportService $adminReportService
    ): InertiaResponse {
        $validatedFilters = $request->validated();

        $today = CarbonImmutable::now('UTC')->startOfDay();
        $endDate = $validatedFilters['end_date'] ?? $today->toDateString();
        $startDate = $validatedFilters['start_date'] ?? $endDate;
        $startOfRange = CarbonImmutable::parse($startDate, 'UTC')->startOfDay();
        $endOfRange = CarbonImmutable::parse($endDate, 'UTC')->startOfDay();

        if ($startOfRange->greaterThan($endOfRange)) {
            throw ValidationException::withMessages(['start_date' => 'The start date must be on or before the end date.']);
        }

        if ($startOfRange->diffInDays($endOfRange) > 91) {
            throw ValidationException::withMessages(['end_date' => 'Choose a date range of 92 days or fewer.']);
        }

        $report = $adminReportService->build($startOfRange, $endOfRange);

        return Inertia::render('admin/Report', [
            'filters' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'totals' => $report['totals'],
            'reportRows' => AdminReportRowResource::collection($report['rows']),
            'reconciliation' => $report['reconciliation'],
        ]);
    }
}

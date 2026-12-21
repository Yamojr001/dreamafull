<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateReportJob;
use App\Models\AuditLog;
use App\Models\ReportExport;
use App\Policies\AdminAccess;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminAuditController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function auditLog(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canViewAuditLog($user), 403);

        return response()->json(AuditLog::query()->latest('id')->paginate(50));
    }

    public function createReport(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canExportReports($user), 403);

        $data = $request->validate([
            'type' => ['required', 'in:screening_summary,ogtt_summary,pilot_deidentified'],
            'format' => ['sometimes', 'in:json,csv'],
        ]);

        $report = ReportExport::query()->create([
            'requested_by' => $user->id,
            'type' => $data['type'],
            'format' => $data['format'] ?? 'json',
            'status' => 'queued',
        ]);

        GenerateReportJob::dispatch($report->id);
        $this->audit->record($user, 'report.requested', "report:{$report->id}", ['type' => $report->type]);

        return response()->json($report->fresh(), 202);
    }
}

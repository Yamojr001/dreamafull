<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ReportExport;
use App\Services\ExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class GenerateReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $reportExportId) {}

    public function handle(ExportService $exports): void
    {
        $report = ReportExport::query()->find($this->reportExportId);
        if ($report === null) {
            return;
        }

        $exports->buildDeidentifiedReport($report);
    }
}

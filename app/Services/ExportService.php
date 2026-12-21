<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ExportService
{
    /**
     * NDPR portable export for the authenticated user (their own data only).
     *
     * @return array<string, mixed>
     */
    public function exportUserData(User $user): array
    {
        return [
            'exported_at' => now()->toIso8601String(),
            'profile' => [
                'name' => $user->name,
                'username' => $user->username,
                'phone' => $user->phone,
                'email' => $user->email,
                'language' => $user->language,
                'gender' => $user->gender,
                'state' => $user->state,
                'lga' => $user->lga,
                'consent_version' => $user->consent_version,
                'consented_at' => $user->consented_at?->toIso8601String(),
            ],
            'consents' => $user->consents()->orderByDesc('accepted_at')->get(['policy_version', 'accepted_at'])->toArray(),
            'screenings' => $user->screenings()->latest()->get()->map(fn ($s) => [
                'reference_id' => $s->reference_id,
                'answers' => $s->answers,
                'result' => $s->result,
                'tier' => $s->tier,
                'engine_version' => $s->engine_version,
                'created_at' => $s->created_at?->toIso8601String(),
            ])->toArray(),
            'ogtt_tests' => $user->ogttTests()->latest()->get()->map(fn ($o) => [
                'reference_id' => $o->reference_id,
                'status' => $o->status,
                'baseline' => $o->baseline,
                'drink_started_at' => $o->drink_started_at?->toIso8601String(),
                'second' => $o->second,
                'overall_category' => $o->overall_category,
                'late' => $o->late,
                'meter_sourced' => $o->meter_sourced,
                'created_at' => $o->created_at?->toIso8601String(),
            ])->toArray(),
            'glucose_logs' => $user->glucoseLogs()->latest('logged_at')->get([
                'value_mgdl', 'original_value', 'original_unit', 'context', 'reading_source', 'context_chips', 'logged_at', 'flagged',
            ])->toArray(),
            'change_events' => $user->changeEvents()->with('response')->latest()->get()->map(fn ($e) => [
                'reference_id' => $e->reference_id,
                'signals' => $e->signals,
                'label' => $e->label,
                'status' => $e->status,
                'answers' => $e->response?->answers,
                'note' => $e->response?->note,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->toArray(),
            'life_events' => $user->lifeEvents()->latest('started_on')->get()->map(fn ($le) => [
                'category' => $le->category,
                'key' => $le->key,
                'started_on' => $le->started_on?->toDateString(),
                'note' => $le->note,
            ])->toArray(),
            'doctor_shares' => $user->shares()->latest()->get()->map(fn ($s) => [
                'reference_id' => $s->reference_id,
                'scope' => $s->scope,
                'expires_at' => $s->expires_at?->toIso8601String(),
                'allow_export' => $s->allow_export,
                'notify_big_changes' => $s->notify_big_changes,
                'revoked_at' => $s->revoked_at?->toIso8601String(),
            ])->toArray(),
        ];
    }

    /**
     * Generates a strictly de-identified report using analyst views (zero PII).
     */
    public function buildDeidentifiedReport(ReportExport $report): void
    {
        $rows = match ($report->type) {
            'ogtt_summary' => DB::table('v_analyst_ogtt')->orderByDesc('created_at')->get(),
            default => DB::table('v_analyst_screenings')->orderByDesc('created_at')->get(),
        };

        $fileName = "reports/{$report->type}-{$report->id}.json";
        Storage::disk('local')->put($fileName, json_encode([
            'generated_at' => now()->toIso8601String(),
            'type' => $report->type,
            'deidentified' => true,
            'row_count' => $rows->count(),
            'rows' => $rows,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $report->update([
            'status' => 'completed',
            'file_path' => $fileName,
            'completed_at' => now(),
        ]);
    }
}

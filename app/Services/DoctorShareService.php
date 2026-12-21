<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Consent;
use App\Models\Doctor;
use App\Models\DoctorExport;
use App\Models\GlucoseLog;
use App\Models\OgttTest;
use App\Models\Share;
use App\Models\ShareAccessLog;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class DoctorShareService
{
    public const DAILY_EXPORT_LIMIT = 30;

    public function __construct(
        private readonly RuleRepository $rules,
        private readonly ChangeCheckinService $checkins,
    ) {}

    /**
     * Creates a patient-controlled doctor share with a one-time 6-digit code (stored hashed only).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createShare(User $user, array $input, ?string $ip = null): array
    {
        $days = (int) ($input['duration_days'] ?? 30);
        if (!in_array($days, [7, 30, 90], true)) {
            $days = 30;
        }

        $rawScope = (array) ($input['scope'] ?? []);
        $scope = [
            'results' => (bool) ($rawScope['results'] ?? true),
            'readings' => (bool) ($rawScope['readings'] ?? true),
            'checkins' => (bool) ($rawScope['checkins'] ?? true),
            'ogtt' => (bool) ($rawScope['ogtt'] ?? true),
            'notes' => (bool) ($rawScope['notes'] ?? false), // Off by default (Spec Section 8)
        ];

        $plainCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash = hash('sha256', $plainCode);

        Consent::query()->create([
            'user_id' => $user->id,
            'consent_type' => 'doctor_share',
            'policy_version' => '2026-12-doctor-share-v1',
            'accepted_at' => now(),
            'ip_hash' => $ip !== null ? hash('sha256', $ip) : null,
        ]);

        $share = Share::query()->create([
            'reference_id' => 'DRM-' . strtoupper(Str::random(4)),
            'user_id' => $user->id,
            'code_hash' => $codeHash,
            'scope' => $scope,
            'expires_at' => now()->addDays($days),
            'allow_export' => (bool) ($input['allow_export'] ?? true),
            'notify_big_changes' => (bool) ($input['notify_big_changes'] ?? false),
        ]);

        return [
            'share' => $this->serializeShareForPatient($share),
            'code' => $plainCode,
            'formatted_code' => substr($plainCode, 0, 3) . ' ' . substr($plainCode, 3, 3),
            'share_url' => rtrim((string) env('FRONTEND_URL', 'http://127.0.0.1:5173'), '/') . '/doctor?code=' . $plainCode,
        ];
    }

    /**
     * Redeems a patient's 6-digit code once for a verified doctor.
     */
    public function redeemCode(Doctor $doctor, string $rawCode): ?Share
    {
        $digits = preg_replace('/\D+/', '', $rawCode) ?? '';
        if (strlen($digits) !== 6) {
            return null;
        }

        $codeHash = hash('sha256', $digits);
        $share = Share::query()
            ->where('code_hash', $codeHash)
            ->whereNull('doctor_id')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();

        if ($share === null) {
            return null;
        }

        $share->update([
            'doctor_id' => $doctor->id,
            'redeemed_at' => now(),
        ]);

        ShareAccessLog::query()->create([
            'share_id' => $share->id,
            'doctor_id' => $doctor->id,
            'action' => 'view',
        ]);

        return $share->fresh();
    }

    /**
     * Builds the read-only scoped patient record for a verified doctor and logs the view.
     *
     * @return array<string, mixed>
     */
    public function buildDoctorPatientRecord(Doctor $doctor, Share $share, bool $logView = true): array
    {
        $patient = $share->user()->firstOrFail();
        $scope = (array) $share->scope;

        if ($logView) {
            ShareAccessLog::query()->create([
                'share_id' => $share->id,
                'doctor_id' => $doctor->id,
                'action' => 'view',
            ]);
        }

        $latestScreening = $patient->screenings()->latest()->first();
        $screenings = !empty($scope['results'])
            ? $patient->screenings()->latest()->get()->map(fn ($s) => [
                'reference_id' => $s->reference_id,
                'kind' => $s->kind,
                'tier' => $s->tier,
                'score' => $s->result['score'] ?? null,
                'confidence' => $s->confidence,
                'reasons' => $s->result['reasons'] ?? [],
                'engine_version' => $s->engine_version,
                'created_at' => $s->created_at?->toIso8601String(),
            ])->values()->all()
            : [];

        $readings = !empty($scope['readings'])
            ? $patient->glucoseLogs()->latest('logged_at')->get()->map(fn (GlucoseLog $g) => [
                'value_mgdl' => (float) $g->value_mgdl,
                'original_value' => (float) $g->original_value,
                'original_unit' => $g->original_unit,
                'context' => $g->context,
                'source' => $g->reading_source ?? 'meter',
                'chips' => $g->context_chips ?? [],
                'flagged' => $g->flagged,
                'logged_at' => $g->logged_at?->toIso8601String(),
            ])->values()->all()
            : [];

        $includeNotes = !empty($scope['notes']);
        $checkins = !empty($scope['checkins'])
            ? $patient->changeEvents()->with('response')->latest()->get()->map(fn ($e) => [
                'id' => $e->id,
                'reference_id' => $e->reference_id,
                'signals' => $e->signals,
                'label' => $e->label,
                'status' => $e->status,
                'patient_reported' => true,
                'reported_factors' => $e->response?->factor_keys ?? [],
                'answers' => $e->response?->answers,
                'note' => $includeNotes ? $e->response?->note : null,
                'answered_at' => $e->response?->answered_at?->toIso8601String(),
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values()->all()
            : [];

        $lifeEvents = !empty($scope['checkins'])
            ? $patient->lifeEvents()->latest('started_on')->get()->map(fn ($le) => [
                'category' => $le->category,
                'key' => $le->key,
                'started_on' => $le->started_on->toDateString(),
                'note' => $includeNotes ? $le->note : null,
            ])->values()->all()
            : [];

        $ogtt = !empty($scope['ogtt'])
            ? $patient->ogttTests()->latest()->get()->map(fn (OgttTest $o) => [
                'reference_id' => $o->reference_id,
                'status' => $o->status,
                'baseline' => $o->baseline,
                'second' => $o->second,
                'overall_category' => $o->overall_category,
                'late' => (bool) $o->late,
                'meter_sourced' => (bool) $o->meter_sourced,
                'created_at' => $o->created_at?->toIso8601String(),
            ])->values()->all()
            : [];

        $timeline = !empty($scope['readings']) || !empty($scope['checkins'])
            ? $this->checkins->insightsFor($patient)['timeline']
            : ['glucose' => [], 'weight' => [], 'bp' => [], 'markers' => []];

        if (empty($scope['readings'])) {
            $timeline['glucose'] = [];
            $timeline['weight'] = [];
            $timeline['bp'] = [];
        }
        if (empty($scope['checkins'])) {
            $timeline['markers'] = [];
        } elseif (!$includeNotes) {
            $timeline['markers'] = array_map(static function (array $m): array {
                $m['note'] = null;

                return $m;
            }, $timeline['markers']);
        }

        return [
            'share_id' => $share->id,
            'reference_id' => $share->reference_id,
            'age_band' => $latestScreening?->age_band ?? 'Not specified',
            'sex' => $latestScreening?->sex ?? $patient->gender ?? 'Not specified',
            'scope' => $scope,
            'allow_export' => (bool) $share->allow_export,
            'notify_big_changes' => (bool) $share->notify_big_changes,
            'expires_at' => $share->expires_at->toIso8601String(),
            'non_emergency_notice' => 'This portal is not an emergency service.',
            'clinical_disclaimer' => 'Patient-reported screening data. Not a diagnosis.',
            'rules_version' => (string) ($this->rules->currentRaw()['version'] ?? 'drid-2.0.0'),
            'latest_screening' => $screenings[0] ?? null,
            'screenings' => $screenings,
            'readings' => $readings,
            'timeline' => $timeline,
            'change_checkins' => $checkins,
            'life_events' => $lifeEvents,
            'ogtt_tests' => $ogtt,
        ];
    }

    /**
     * Generates a watermarked PDF or CSV export for an authorized doctor share.
     *
     * @return array{export: DoctorExport, content: string, mime: string, filename: string}
     */
    public function generateExport(Doctor $doctor, Share $share, string $format): array
    {
        $record = $this->buildDoctorPatientRecord($doctor, $share, logView: false);
        $doctorName = $doctor->user?->name ?? 'Verified Doctor';
        $exportCode = 'EXP-' . strtoupper(Str::random(10));
        $stamp = now()->format('Y-m-d H:i') . ' UTC';
        $watermark = sprintf('%s | %s | Dr. %s | %s', $exportCode, $stamp, $doctorName, $doctor->registration_number);

        if ($format === 'csv') {
            $content = $this->buildCsv($record, $watermark);
            $mime = 'text/csv; charset=utf-8';
            $ext = 'csv';
            $action = 'export_csv';
        } else {
            $content = $this->buildPdf($record, $watermark);
            $mime = 'application/pdf';
            $ext = 'pdf';
            $action = 'export_pdf';
        }

        $fileRef = "doctor-exports/{$exportCode}.{$ext}";
        Storage::disk('local')->put($fileRef, $content);

        $export = DoctorExport::query()->create([
            'export_code' => $exportCode,
            'share_id' => $share->id,
            'doctor_id' => $doctor->id,
            'format' => $format,
            'file_ref' => $fileRef,
            'watermark' => $watermark,
            'expires_at' => now()->addDays(7),
        ]);

        ShareAccessLog::query()->create([
            'share_id' => $share->id,
            'doctor_id' => $doctor->id,
            'action' => $action,
            'export_code' => $exportCode,
        ]);

        return [
            'export' => $export,
            'content' => $content,
            'mime' => $mime,
            'filename' => strtolower($share->reference_id) . '-' . strtolower($exportCode) . ".{$ext}",
        ];
    }

    /** @return array<string, mixed> */
    public function serializeShareForPatient(Share $share): array
    {
        $doctor = $share->relationLoaded('doctor') ? $share->doctor : $share->doctor()->with('user')->first();

        return [
            'id' => $share->id,
            'reference_id' => $share->reference_id,
            'scope' => $share->scope,
            'allow_export' => (bool) $share->allow_export,
            'notify_big_changes' => (bool) $share->notify_big_changes,
            'expires_at' => $share->expires_at->toIso8601String(),
            'redeemed_at' => $share->redeemed_at?->toIso8601String(),
            'revoked_at' => $share->revoked_at?->toIso8601String(),
            'active' => $share->isActive(),
            'doctor' => $doctor !== null ? [
                'name' => $doctor->user?->name,
                'clinic' => $doctor->clinic,
                'registration_number' => $doctor->registration_number,
            ] : null,
            'created_at' => $share->created_at?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $record */
    private function buildPdf(array $record, string $watermark): string
    {
        $pdf = new SimplePdfBuilder(
            title: "Dreama Clinical Summary — {$record['reference_id']}",
            subtitle: sprintf('Age band: %s | Sex: %s | Engine: %s', $record['age_band'], $record['sex'], $record['rules_version']),
            watermark: $watermark,
            footer: 'Patient-reported screening data. Not a diagnosis.',
        );

        $scope = (array) $record['scope'];

        if (!empty($scope['results'])) {
            $pdf->addHeading('Risk Screening History');
            if ($record['screenings'] === []) {
                $pdf->addLine('No risk screenings recorded.');
            } else {
                foreach (array_slice($record['screenings'], 0, 10) as $s) {
                    $pdf->addLine(sprintf(
                        '%s | Ref %s | Tier: %s | Score: %s | Confidence: %s | Rules: %s',
                        substr((string) $s['created_at'], 0, 10),
                        $s['reference_id'],
                        $s['tier'] ?? $s['kind'],
                        $s['score'] ?? '-',
                        $s['confidence'] ?? '-',
                        $s['engine_version'],
                    ));
                }
            }
            $pdf->addSpacer();
        }

        if (!empty($scope['readings'])) {
            $pdf->addHeading('Glucose Readings (Patient-reported)');
            if ($record['readings'] === []) {
                $pdf->addLine('No monitoring glucose readings recorded.');
            } else {
                foreach (array_slice($record['readings'], 0, 15) as $r) {
                    $pdf->addLine(sprintf(
                        '%s | %.0f mg/dL (%.1f %s) | %s | Source: %s | Flag: %s',
                        substr((string) $r['logged_at'], 0, 10),
                        $r['value_mgdl'],
                        $r['original_value'],
                        $r['original_unit'],
                        $r['context'],
                        $r['source'],
                        $r['flagged'],
                    ));
                }
            }
            $pdf->addSpacer();
        }

        if (!empty($scope['checkins'])) {
            $pdf->addHeading('Change Check-ins (Patient-reported)');
            if ($record['change_checkins'] === []) {
                $pdf->addLine('No change check-ins recorded.');
            } else {
                foreach (array_slice($record['change_checkins'], 0, 12) as $c) {
                    $sig = $c['signals'][0] ?? null;
                    $desc = $sig !== null
                        ? sprintf('%s %s -> %s', $sig['name'], $sig['from_value'], $sig['to_value'])
                        : 'Change event';
                    $factors = implode(', ', (array) ($c['reported_factors'] ?? []));
                    $pdf->addLine(sprintf('[%s] %s | Factors: %s', strtoupper((string) $c['label']), $desc, $factors !== '' ? $factors : 'None'));
                    if (!empty($scope['notes']) && !empty($c['note'])) {
                        $pdf->addLine('  Patient note: ' . $c['note']);
                    }
                }
            }
            $pdf->addSpacer();
        }

        if (!empty($scope['ogtt'])) {
            $pdf->addHeading('OGTT Results');
            if ($record['ogtt_tests'] === []) {
                $pdf->addLine('No OGTT tests recorded.');
            } else {
                foreach (array_slice($record['ogtt_tests'], 0, 8) as $o) {
                    $pdf->addLine(sprintf(
                        '%s | Ref %s | Status: %s | Overall: %s | Source: %s | Late: %s',
                        substr((string) $o['created_at'], 0, 10),
                        $o['reference_id'],
                        $o['status'],
                        $o['overall_category'] ?? '-',
                        $o['meter_sourced'] ? 'Meter (indicative only)' : 'Laboratory',
                        $o['late'] ? 'Yes' : 'No',
                    ));
                }
            }
        }

        return $pdf->render();
    }

    /** @param array<string, mixed> $record */
    private function buildCsv(array $record, string $watermark): string
    {
        $scope = (array) $record['scope'];
        $rows = [
            ['# Watermark', $watermark],
            ['# Disclaimer', 'Patient-reported screening data. Not a diagnosis.'],
            ['record_type', 'date', 'value', 'unit', 'source', 'category_or_label', 'details'],
        ];

        if (!empty($scope['results'])) {
            foreach ($record['screenings'] as $s) {
                $rows[] = ['screening', substr((string) $s['created_at'], 0, 10), (string) ($s['score'] ?? ''), 'score', 'server', (string) ($s['tier'] ?? $s['kind']), implode(';', (array) $s['reasons'])];
            }
        }
        if (!empty($scope['readings'])) {
            foreach ($record['readings'] as $r) {
                $rows[] = ['glucose_reading', substr((string) $r['logged_at'], 0, 10), (string) $r['value_mgdl'], 'mg/dL', (string) $r['source'], (string) $r['context'], implode(';', (array) $r['chips'])];
            }
        }
        if (!empty($scope['checkins'])) {
            foreach ($record['change_checkins'] as $c) {
                $sig = $c['signals'][0] ?? null;
                $val = $sig !== null ? "{$sig['from_value']}->{$sig['to_value']}" : '';
                $details = implode(';', (array) ($c['reported_factors'] ?? []));
                if (!empty($scope['notes']) && !empty($c['note'])) {
                    $details .= ($details !== '' ? ' | ' : '') . 'note:' . $c['note'];
                }
                $rows[] = ['change_checkin', substr((string) $c['created_at'], 0, 10), $val, (string) ($sig['name'] ?? ''), 'patient_reported', (string) $c['label'], $details];
            }
        }
        if (!empty($scope['ogtt'])) {
            foreach ($record['ogtt_tests'] as $o) {
                $rows[] = ['ogtt', substr((string) $o['created_at'], 0, 10), (string) ($o['overall_category'] ?? ''), 'category', $o['meter_sourced'] ? 'meter' : 'laboratory', (string) $o['status'], $o['late'] ? 'late' : 'on_time'];
            }
        }

        $fp = fopen('php://temp', 'r+');
        if ($fp === false) {
            return '';
        }
        foreach ($rows as $row) {
            fputcsv($fp, $row);
        }
        rewind($fp);
        $csv = (string) stream_get_contents($fp);
        fclose($fp);

        return $csv;
    }
}

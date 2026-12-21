<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('checkins_enabled')->default(true)->after('consented_at');
            $table->timestamp('context_survey_consented_at')->nullable()->after('checkins_enabled');
            $table->unsignedTinyInteger('consecutive_checkin_skips')->default(0)->after('context_survey_consented_at');
            $table->timestamp('checkin_snoozed_until')->nullable()->after('consecutive_checkin_skips');
        });

        Schema::table('consents', function (Blueprint $table): void {
            $table->string('consent_type', 32)->default('platform_terms')->index()->after('user_id');
            $table->timestamp('withdrawn_at')->nullable()->after('accepted_at');
        });

        Schema::table('glucose_logs', function (Blueprint $table): void {
            $table->string('reading_source', 16)->default('meter')->after('context');
            $table->json('context_chips')->nullable()->after('flagged');
        });

        Schema::create('change_events', function (Blueprint $table): void {
            $table->id();
            $table->string('reference_id', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('state', 64)->nullable()->index();
            $table->string('age_band', 24)->nullable()->index();
            $table->json('signals');
            $table->string('label', 24)->default('neutral')->index(); // improved | needs_attention | neutral
            $table->string('status', 24)->default('pending')->index(); // pending | answered | skipped | snoozed | dismissed
            $table->unsignedTinyInteger('snooze_count')->default(0);
            $table->timestamp('snoozed_until')->nullable();
            $table->boolean('retested_within_30d')->default(false);
            $table->tinyInteger('retest_tier_delta')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('change_responses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('change_event_id')->unique()->constrained('change_events')->cascadeOnDelete();
            $table->longText('answers'); // encrypted:array
            $table->longText('note')->nullable(); // encrypted
            $table->string('closing_message_key', 48);
            $table->boolean('measurement_issue_reported')->default(false)->index();
            $table->boolean('medication_change_reported')->default(false)->index();
            $table->json('factor_keys')->nullable(); // structured enum keys only (never free text)
            $table->unsignedInteger('response_seconds')->nullable();
            $table->timestamp('answered_at');
            $table->timestamps();
        });

        Schema::create('life_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 32)->index();
            $table->string('key', 64)->index();
            $table->date('started_on')->index();
            $table->longText('note')->nullable(); // encrypted
            $table->timestamps();
        });

        Schema::create('reading_context', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('reading_id');
            $table->string('reading_type', 24); // glucose_log | screening | weight | bp
            $table->json('chips');
            $table->timestamps();
            $table->index(['reading_type', 'reading_id']);
        });

        Schema::create('doctors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('registration_number', 64)->unique();
            $table->string('clinic', 160);
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('status', 24)->default('pending')->index(); // pending | verified | suspended
            $table->timestamps();
        });

        Schema::create('shares', function (Blueprint $table): void {
            $table->id();
            $table->string('reference_id', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained('doctors')->nullOnDelete();
            $table->string('code_hash', 64)->index();
            $table->json('scope');
            $table->timestamp('expires_at')->index();
            $table->boolean('allow_export')->default(true);
            $table->boolean('notify_big_changes')->default(false);
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('share_access_log', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('share_id')->constrained('shares')->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained('doctors')->cascadeOnDelete();
            $table->string('action', 24)->index(); // view | export_pdf | export_csv
            $table->string('export_code', 40)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('exports', function (Blueprint $table): void {
            $table->id();
            $table->string('export_code', 40)->unique();
            $table->foreignId('share_id')->constrained('shares')->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained('doctors')->cascadeOnDelete();
            $table->string('format', 16); // pdf | csv
            $table->string('file_ref', 255);
            $table->string('watermark', 255);
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exports');
        Schema::dropIfExists('share_access_log');
        Schema::dropIfExists('shares');
        Schema::dropIfExists('doctors');
        Schema::dropIfExists('reading_context');
        Schema::dropIfExists('life_events');
        Schema::dropIfExists('change_responses');
        Schema::dropIfExists('change_events');

        Schema::table('glucose_logs', function (Blueprint $table): void {
            $table->dropColumn(['reading_source', 'context_chips']);
        });
        Schema::table('consents', function (Blueprint $table): void {
            $table->dropColumn(['consent_type', 'withdrawn_at']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn([
                'checkins_enabled',
                'context_survey_consented_at',
                'consecutive_checkin_skips',
                'checkin_snoozed_until',
            ]);
        });
    }
};

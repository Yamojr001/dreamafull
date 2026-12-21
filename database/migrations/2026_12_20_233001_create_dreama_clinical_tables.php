<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('policy_version', 32);
            $table->timestamp('accepted_at');
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('screenings', function (Blueprint $table): void {
            $table->id();
            $table->string('reference_id', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_uuid')->nullable()->unique();
            $table->string('state', 64)->nullable()->index();
            $table->string('lga', 96)->nullable();
            $table->string('age_band', 24)->nullable()->index();
            $table->string('sex', 16)->nullable();
            $table->longText('answers'); // encrypted:array ciphertext
            $table->json('result');
            $table->string('kind', 24)->index(); // result | alert | monitoring | referral
            $table->string('tier', 24)->nullable()->index();
            $table->string('confidence', 16)->nullable();
            $table->string('engine_version', 32)->index();
            $table->string('source', 16)->default('server'); // server | device
            $table->boolean('provisional_mismatch')->default(false)->index();
            $table->timestamps();
        });

        Schema::create('ogtt_tests', function (Blueprint $table): void {
            $table->id();
            $table->string('reference_id', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('state', 64)->nullable()->index();
            $table->string('age_band', 24)->nullable()->index();
            $table->string('status', 24)->default('eligible')->index();
            $table->longText('eligibility')->nullable(); // encrypted:array
            $table->longText('baseline')->nullable(); // encrypted:array
            $table->timestamp('drink_started_at')->nullable();
            $table->longText('second')->nullable(); // encrypted:array
            $table->boolean('late')->default(false);
            $table->boolean('meter_sourced')->default(false);
            $table->string('overall_category', 24)->nullable()->index(); // normal | prediabetes | diabetes
            $table->string('stop_alert_type', 32)->nullable();
            $table->string('abandon_reason', 32)->nullable();
            $table->string('engine_version', 32);
            $table->timestamps();
        });

        Schema::create('glucose_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('value_mgdl', 6, 2);
            $table->decimal('original_value', 6, 2);
            $table->string('original_unit', 8); // mmol | mgdl
            $table->string('context', 24); // fasting | after_meal | random | bedtime
            $table->timestamp('logged_at')->index();
            $table->string('flagged', 24)->default('normal')->index(); // normal | low | high | very_high
            $table->timestamps();
        });

        Schema::create('alerts', function (Blueprint $table): void {
            $table->id();
            $table->string('reference_id', 32)->index();
            $table->string('source_type', 24); // screening | ogtt | glucose_log
            $table->unsignedBigInteger('source_id');
            $table->string('type', 32)->index(); // emergency | hypoglycemia | severe_hyperglycemia
            $table->string('status', 24)->default('open')->index(); // open | in_review | resolved
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('rule_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 32)->unique();
            $table->string('status', 24)->default('draft')->index(); // draft | in_review | approved | live | retired
            $table->json('rules');
            $table->json('golden_test_report')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('messages', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 96);
            $table->string('tier_or_alert', 48)->index();
            $table->string('language', 8)->index(); // en | ha
            $table->text('body');
            $table->string('status', 24)->default('draft')->index(); // draft | in_review | approved | live
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['key', 'language']);
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('staff_id')->nullable()->index();
            $table->string('role', 32)->index();
            $table->string('action', 64)->index();
            $table->string('target', 128)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('report_exports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 48); // screening_summary | ogtt_summary | pilot_deidentified
            $table->string('format', 16)->default('csv');
            $table->string('status', 24)->default('queued');
            $table->json('filters')->nullable();
            $table->string('file_path')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('rule_versions');
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('glucose_logs');
        Schema::dropIfExists('ogtt_tests');
        Schema::dropIfExists('screenings');
        Schema::dropIfExists('consents');
    }
};

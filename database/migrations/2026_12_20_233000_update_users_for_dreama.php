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
            $table->string('name')->nullable()->change();
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();
            $table->string('phone', 32)->nullable()->unique()->after('email');
            $table->string('language', 8)->default('en')->after('phone');
            $table->string('state', 64)->nullable()->index()->after('language');
            $table->string('lga', 96)->nullable()->after('state');
            $table->string('status', 24)->default('active')->index()->after('lga');
            $table->string('consent_version', 32)->nullable()->after('status');
            $table->timestamp('consented_at')->nullable()->after('consent_version');
            $table->longText('two_factor_secret')->nullable()->after('remember_token');
            $table->longText('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
        });

        Schema::create('otp_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('identifier_hash', 64)->index();
            $table->string('channel', 16); // sms | email
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_codes');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn([
                'phone', 'language', 'state', 'lga', 'status',
                'consent_version', 'consented_at',
                'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
            ]);
        });
    }
};

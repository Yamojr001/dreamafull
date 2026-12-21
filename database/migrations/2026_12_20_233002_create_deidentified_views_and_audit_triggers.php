<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // De-identified views: physically omit user_id, name, phone, email, and raw encrypted answers.
        DB::statement('DROP VIEW IF EXISTS v_analyst_screenings');
        DB::statement(<<<'SQL'
            CREATE VIEW v_analyst_screenings AS
            SELECT
                reference_id,
                state,
                lga,
                age_band,
                sex,
                kind,
                tier,
                confidence,
                engine_version,
                source,
                provisional_mismatch,
                created_at
            FROM screenings
        SQL);

        DB::statement('DROP VIEW IF EXISTS v_analyst_ogtt');
        DB::statement(<<<'SQL'
            CREATE VIEW v_analyst_ogtt AS
            SELECT
                reference_id,
                state,
                age_band,
                status,
                late,
                meter_sourced,
                overall_category,
                stop_alert_type,
                abandon_reason,
                engine_version,
                created_at
            FROM ogtt_tests
        SQL);

        // Append-only enforcement on audit_logs at the database engine level
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER audit_logs_prevent_update
                BEFORE UPDATE ON audit_logs
                BEGIN
                    SELECT RAISE(ABORT, 'audit_logs is append-only: updates are forbidden');
                END;
            SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER audit_logs_prevent_delete
                BEFORE DELETE ON audit_logs
                BEGIN
                    SELECT RAISE(ABORT, 'audit_logs is append-only: deletes are forbidden');
                END;
            SQL);
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_update');
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_delete');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER audit_logs_prevent_update
                BEFORE UPDATE ON audit_logs
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only: updates are forbidden';
                END
            SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER audit_logs_prevent_delete
                BEFORE DELETE ON audit_logs
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only: deletes are forbidden';
                END
            SQL);
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_update');
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_delete');
        }
        DB::statement('DROP VIEW IF EXISTS v_analyst_ogtt');
        DB::statement('DROP VIEW IF EXISTS v_analyst_screenings');
    }
};

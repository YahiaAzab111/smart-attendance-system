<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE sessions_class (
                id                  TEXT PRIMARY KEY,
                schedule_id         TEXT NOT NULL REFERENCES rules_schedule (id),
                date                TEXT NOT NULL,
                status              TEXT NOT NULL DEFAULT 'scheduled'
                                    CHECK (status IN ('scheduled','open','closed','cancelled')),
                opened_at           TEXT NULL,
                closed_at           TEXT NULL,
                late_after_minutes  INTEGER NULL CHECK (late_after_minutes IS NULL OR late_after_minutes >= 0),
                created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at          TEXT NULL,
                CHECK (opened_at IS NULL OR closed_at IS NULL OR closed_at >= opened_at)
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_sessions_schedule_date ON sessions_class (schedule_id, date) WHERE deleted_at IS NULL;
        ");
        DB::statement("
            CREATE INDEX ix_sessions_date_status ON sessions_class (date, status);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS sessions_class;");
    }
};

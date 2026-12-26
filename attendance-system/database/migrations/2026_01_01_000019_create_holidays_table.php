<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE holidays (
                id          TEXT PRIMARY KEY,
                from_date   TEXT NOT NULL,
                to_date     TEXT NOT NULL,
                reason      TEXT NULL,
                created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                CHECK (to_date >= from_date)
            );
        ");

        DB::statement("
            CREATE INDEX ix_holidays_dates ON holidays (from_date, to_date);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS holidays;");
    }
};

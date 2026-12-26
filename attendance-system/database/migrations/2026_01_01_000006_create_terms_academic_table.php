<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE terms_academic (
                id          TEXT PRIMARY KEY,
                year        INTEGER NOT NULL,
                term_name   TEXT NOT NULL,
                start_date  TEXT NOT NULL,
                end_date    TEXT NOT NULL,
                is_current  INTEGER NOT NULL DEFAULT 0 CHECK (is_current IN (0,1)),
                created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at  TEXT NULL,
                CHECK (end_date > start_date)
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_terms_year_name ON terms_academic (year, term_name) WHERE deleted_at IS NULL;
        ");

        // Only one current term allowed at a time
        DB::statement("
            CREATE UNIQUE INDEX uq_terms_one_current ON terms_academic (is_current) WHERE is_current = 1;
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS terms_academic;");
    }
};

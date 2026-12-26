<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE departments (
                id          TEXT PRIMARY KEY,
                name        TEXT NOT NULL,
                created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at  TEXT NULL
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_departments_name ON departments (name) WHERE deleted_at IS NULL;
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS departments;");
    }
};

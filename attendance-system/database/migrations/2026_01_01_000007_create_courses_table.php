<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE courses (
                id             TEXT PRIMARY KEY,
                code           TEXT NULL,
                name           TEXT NOT NULL,
                department_id  TEXT NULL REFERENCES departments (id),
                created_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at     TEXT NULL
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_courses_code ON courses (code) WHERE code IS NOT NULL AND deleted_at IS NULL;
        ");
        DB::statement("
            CREATE INDEX ix_courses_department ON courses (department_id);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS courses;");
    }
};

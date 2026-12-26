<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE students (
                id                TEXT PRIMARY KEY,
                university_id     TEXT NOT NULL,
                name              TEXT NOT NULL,
                email             TEXT NULL,
                department_id     TEXT NULL REFERENCES departments (id),
                academic_level    INTEGER NOT NULL CHECK (academic_level BETWEEN 1 AND 7),
                enrollment_status TEXT NOT NULL DEFAULT 'active'
                                  CHECK (enrollment_status IN ('active','suspended','graduated','withdrawn')),
                created_at        TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at        TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at        TEXT NULL
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_students_university_id ON students (university_id) WHERE deleted_at IS NULL;
        ");
        DB::statement("
            CREATE INDEX ix_students_department ON students (department_id);
        ");
        DB::statement("
            CREATE INDEX ix_students_level ON students (academic_level);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS students;");
    }
};

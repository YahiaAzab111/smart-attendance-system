<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE enrollments_offering (
                id           TEXT PRIMARY KEY,
                student_id   TEXT NOT NULL REFERENCES students (id),
                offering_id  TEXT NOT NULL REFERENCES offerings_course (id),
                status       TEXT NOT NULL DEFAULT 'confirmed' CHECK (status IN ('confirmed','removed')),
                source       TEXT NOT NULL DEFAULT 'auto' CHECK (source IN ('auto','manual')),
                created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at   TEXT NULL
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_enrollment_student_offering ON enrollments_offering (student_id, offering_id)
            WHERE deleted_at IS NULL;
        ");
        DB::statement("
            CREATE INDEX ix_enrollment_offering_status ON enrollments_offering (offering_id, status);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS enrollments_offering;");
    }
};

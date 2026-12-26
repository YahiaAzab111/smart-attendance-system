<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE records_attendance (
                id           TEXT PRIMARY KEY,
                student_id   TEXT NOT NULL REFERENCES students (id),
                session_id   TEXT NOT NULL REFERENCES sessions_class (id),
                status       TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','present','late','absent')),
                scanned_at   TEXT NULL,
                method       TEXT NULL CHECK (method IS NULL OR method IN ('qr','manual')),
                excuse_note  TEXT NULL CHECK (excuse_note IS NULL OR length(excuse_note) <= 500),
                modified_by  TEXT NULL REFERENCES users (id),
                created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at   TEXT NULL,
                CHECK (excuse_note IS NULL OR status = 'absent'),
                CHECK (method IS NULL OR method <> 'qr' OR scanned_at IS NOT NULL)
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_attendance_student_session ON records_attendance (student_id, session_id);
        ");
        DB::statement("
            CREATE INDEX ix_attendance_session_status ON records_attendance (session_id, status);
        ");
        DB::statement("
            CREATE INDEX ix_attendance_modified_by ON records_attendance (modified_by);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS records_attendance;");
    }
};

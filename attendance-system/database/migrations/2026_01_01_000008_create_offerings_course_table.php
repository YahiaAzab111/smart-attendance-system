<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE offerings_course (
                id          TEXT PRIMARY KEY,
                course_id   TEXT NOT NULL REFERENCES courses (id),
                term_id     TEXT NOT NULL REFERENCES terms_academic (id),
                created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at  TEXT NULL
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_offerings_course_term ON offerings_course (course_id, term_id) WHERE deleted_at IS NULL;
        ");
        DB::statement("
            CREATE INDEX ix_offerings_term ON offerings_course (term_id);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS offerings_course;");
    }
};

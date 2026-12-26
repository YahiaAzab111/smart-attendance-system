<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE rules_schedule (
                id              TEXT PRIMARY KEY,
                offering_id     TEXT NOT NULL REFERENCES offerings_course (id),
                type            TEXT NOT NULL CHECK (type IN ('lecture','section','lab')),
                instructor_id   TEXT NOT NULL REFERENCES users (id),
                room_id         TEXT NOT NULL REFERENCES rooms (id),
                weekday         TEXT NOT NULL CHECK (weekday IN ('sat','sun','mon','tue','wed','thu','fri')),
                start_time      TEXT NOT NULL,
                end_time        TEXT NOT NULL,
                academic_levels TEXT NOT NULL DEFAULT '[]',
                created_at      TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at      TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at      TEXT NULL,
                CHECK (end_time > start_time)
            );
        ");

        DB::statement("
            CREATE INDEX ix_schedule_instructor ON rules_schedule (instructor_id, weekday);
        ");
        DB::statement("
            CREATE INDEX ix_schedule_room ON rules_schedule (room_id, weekday);
        ");
        DB::statement("
            CREATE INDEX ix_schedule_offering ON rules_schedule (offering_id);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS rules_schedule;");
    }
};

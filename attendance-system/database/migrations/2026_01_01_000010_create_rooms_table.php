<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE rooms (
                id          TEXT PRIMARY KEY,
                name        TEXT NOT NULL,
                type        TEXT NULL CHECK (type IS NULL OR type IN ('classroom','hall','lab')),
                capacity    INTEGER NULL CHECK (capacity IS NULL OR capacity > 0),
                created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                updated_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
                deleted_at  TEXT NULL
            );
        ");

        DB::statement("
            CREATE UNIQUE INDEX uq_rooms_name ON rooms (name) WHERE deleted_at IS NULL;
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS rooms;");
    }
};

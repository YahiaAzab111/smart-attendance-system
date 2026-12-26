<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE logs_audit (
                id           TEXT PRIMARY KEY,
                user_id      TEXT NOT NULL REFERENCES users (id),
                action       TEXT NOT NULL,
                entity_type  TEXT NOT NULL,
                entity_id    TEXT NULL,
                old_value    TEXT NULL,
                new_value    TEXT NULL,
                created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now'))
            );
        ");

        DB::statement("
            CREATE INDEX ix_audit_entity ON logs_audit (entity_type, entity_id);
        ");
        DB::statement("
            CREATE INDEX ix_audit_user_time ON logs_audit (user_id, created_at);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS logs_audit;");
    }
};

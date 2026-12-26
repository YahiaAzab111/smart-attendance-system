<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE schedule_departments (
                schedule_id   TEXT NOT NULL REFERENCES rules_schedule (id) ON DELETE CASCADE,
                department_id TEXT NOT NULL REFERENCES departments (id) ON DELETE CASCADE,
                PRIMARY KEY (schedule_id, department_id)
            );
        ");

        DB::statement("
            CREATE INDEX ix_schedule_dept_dept ON schedule_departments (department_id);
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS schedule_departments;");
    }
};

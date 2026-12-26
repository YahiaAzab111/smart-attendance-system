<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('students', 'photo_path')) {
            DB::statement("ALTER TABLE students ADD COLUMN photo_path TEXT NULL;");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('students', 'photo_path')) {
            DB::statement("ALTER TABLE students DROP COLUMN photo_path;");
        }
    }
};

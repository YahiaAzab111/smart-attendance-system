<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PhysicalBackupTest extends TestCase
{
    public function test_backup_export_and_import_with_physical_wal_sqlite_file(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $tempDb = tempnam(sys_get_temp_dir(), 'wal_db_') . '.sqlite';
        touch($tempDb);

        $origDb = config('database.connections.sqlite.database');
        config(['database.connections.sqlite.database' => $tempDb]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);

        try {
            User::create(['id' => 'u-wal', 'name' => 'د. أصل', 'role' => 'doctor']);
            $dept = Department::create(['id' => 'd-wal', 'name' => 'حاسب']);
            Student::create([
                'id' => 'st-wal-1',
                'university_id' => '20260001',
                'name' => 'طالب قبل النسخ',
                'academic_level' => 1,
                'department_id' => $dept->id,
                'enrollment_status' => 'active',
            ]);

            $exportRes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export');
            $exportRes->assertStatus(200);
            $snapshot = $exportRes->streamedContent();
            $this->assertStringStartsWith("SQLite format 3\0", $snapshot);

            // Mutate DB in WAL mode after backup
            Student::create([
                'id' => 'st-wal-2',
                'university_id' => '20260002',
                'name' => 'طالب بعد النسخ',
                'academic_level' => 1,
                'department_id' => $dept->id,
                'enrollment_status' => 'active',
            ]);
            $this->assertEquals(2, Student::count());

            // Restore from snapshot
            $snapFile = tempnam(sys_get_temp_dir(), 'wal_snap_') . '.sqlite';
            file_put_contents($snapFile, $snapshot);
            $uploaded = new UploadedFile($snapFile, 'snap.sqlite', 'application/x-sqlite3', null, true);

            $importRes = $this->withHeader('X-Device-Token', $token)
                ->postJson('/api/backup/import', ['file' => $uploaded]);
            $importRes->assertStatus(200);

            $this->assertEquals(1, Student::count());
            $this->assertDatabaseHas('students', ['university_id' => '20260001']);
            $this->assertDatabaseMissing('students', ['university_id' => '20260002']);

            $safetyPath = app(BackupService::class)->getLastSafetyBackupPath();
            if ($safetyPath && file_exists($safetyPath)) {
                @unlink($safetyPath);
            }

            @unlink($snapFile);
        } finally {
            DB::disconnect('sqlite');
            DB::purge('sqlite');
            if (function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }
            config(['database.connections.sqlite.database' => $origDb]);
            DB::purge('sqlite');
            RefreshDatabaseState::$migrated = false;
            @unlink($tempDb);
            @unlink($tempDb . '-wal');
            @unlink($tempDb . '-shm');
        }
    }
}

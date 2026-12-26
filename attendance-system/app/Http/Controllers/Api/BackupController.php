<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BackupController extends Controller
{
    public function __construct(
        private BackupService $backupService
    ) {}

    /**
     * GET /api/backup/export
     * Uses SQLite VACUUM INTO to create an atomic, consistent database backup.
     */
    public function export(): BinaryFileResponse
    {
        $exported = $this->backupService->createExportFile();

        return response()->download($exported['path'], $exported['filename'], [
            'Content-Type' => 'application/x-sqlite3',
        ])->deleteFileAfterSend(true);
    }

    /**
     * POST /api/backup/import (multipart: file)
     * Validates SQLite header/schema/migrations, creates verified safety backup,
     * stages on same filesystem, checks WAL/locks without suppressing errors, and verifies restore.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file',
        ]);

        $this->backupService->restoreBackup($request->file('file'));

        return response()->json([
            'message' => __('app.backup_restored') === 'app.backup_restored'
                ? 'تم استرجاع النسخة الاحتياطية بنجاح.'
                : __('app.backup_restored'),
        ]);
    }
}

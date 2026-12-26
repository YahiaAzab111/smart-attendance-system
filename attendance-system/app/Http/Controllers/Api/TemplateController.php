<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RosterImportService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TemplateController extends Controller
{
    protected RosterImportService $importService;

    public function __construct(RosterImportService $importService)
    {
        $this->importService = $importService;
    }

    public function download(string $type): BinaryFileResponse
    {
        $filePath = $this->importService->generateTemplate($type);
        $fileName = $type === 'schedule' ? 'نموذج-استيراد-الجدول.xlsx' : 'نموذج-استيراد-الطلاب.xlsx';

        return response()->download($filePath, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}

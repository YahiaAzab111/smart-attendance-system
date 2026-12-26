<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CourseOffering;
use App\Models\Student;
use App\Support\ArabicHelper;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CardController extends Controller
{
    /**
     * Map level numbers to formal Arabic labels.
     */
    public static function levelArabicLabel(?int $level): string
    {
        return match ($level) {
            1 => 'الفرقة الأولى',
            2 => 'الفرقة الثانية',
            3 => 'الفرقة الثالثة',
            4 => 'الفرقة الرابعة',
            5 => 'الفرقة الخامسة',
            6 => 'الفرقة السادسة',
            7 => 'الفرقة السابعة',
            default => 'غير محدد',
        };
    }

    /**
     * GET /api/students/{id}/card
     */
    public function show(string $id): JsonResponse
    {
        $student = Student::with('department')->findOrFail($id);
        $normCode = ArabicHelper::normalizeUniversityId($student->university_id);

        return response()->json([
            'data' => [
                'student_id' => $student->id,
                'name' => $student->name,
                'university_id' => $normCode,
                'academic_level' => $student->academic_level,
                'academic_level_arabic' => self::levelArabicLabel($student->academic_level),
                'specialization' => $student->department?->name ?? 'عام',
                'qr_content' => $normCode,
            ],
        ]);
    }

    /**
     * GET /api/students/{id}/qr.svg
     * Encodes ONLY the normalized university code into clean SVG.
     */
    public function qrSvg(string $id): Response
    {
        $student = Student::findOrFail($id);
        $content = ArabicHelper::normalizeUniversityId($student->university_id);

        $renderer = new ImageRenderer(
            new RendererStyle(300),
            new SvgImageBackEnd()
        );
        $writer = new Writer($renderer);
        $svg = $writer->writeString($content, Encoder::DEFAULT_BYTE_MODE_ECODING);

        return response($svg, 200, [
            'Content-Type' => 'image/svg+xml',
        ]);
    }

    /**
     * GET /api/cards/print-batch?ids[]=&course_id=&level=&department_id=
     * Capped at 500 per call.
     */
    public function printBatch(Request $request): JsonResponse
    {
        $query = Student::with('department')->where('enrollment_status', 'active');

        if ($request->filled('ids')) {
            $ids = (array)$request->query('ids');
            $query->whereIn('id', $ids);
        }

        if ($request->filled('course_id')) {
            $courseId = $request->query('course_id');
            $query->whereHas('enrollments', function ($q) use ($courseId) {
                $q->where('status', 'confirmed')
                  ->whereHas('offering', fn($oq) => $oq->where('course_id', $courseId));
            });
        }

        if ($request->filled('level')) {
            $query->where('academic_level', (int)$request->query('level'));
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->query('department_id'));
        }

        $students = $query->orderBy('academic_level')
            ->orderBy('name')
            ->limit(500)
            ->get();

        $data = $students->map(function ($s) {
            $norm = ArabicHelper::normalizeUniversityId($s->university_id);
            return [
                'student_id' => $s->id,
                'name' => $s->name,
                'university_id' => $norm,
                'academic_level' => $s->academic_level,
                'academic_level_arabic' => self::levelArabicLabel($s->academic_level),
                'specialization' => $s->department?->name ?? 'عام',
                'qr_content' => $norm,
            ];
        });

        return response()->json([
            'count' => $data->count(),
            'data' => $data,
        ]);
    }
}

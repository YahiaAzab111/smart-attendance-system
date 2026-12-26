<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AcademicTerm;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\OfferingEnrollment;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\Student;
use App\Models\User;
use App\Support\ArabicHelper;
use App\Support\ExcelExport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

class RosterImportService
{
    /** Why the last photo download failed: 'private' when Drive asks for sign-in. */
    protected ?string $lastPhotoFailure = null;

    public function __construct(
        protected EnrollmentSyncService $enrollmentSync,
        protected ScheduleService $scheduleService
    ) {}

    /** وقت 12 ساعة ص/م لرسائل المستخدم (التخزين الداخلي H:i زي ما هو). */
    protected function time12(?string $time): string
    {
        if (!$time || !preg_match('/^(\d{1,2}):(\d{2})/', $time, $m)) {
            return (string) $time;
        }
        $hour = (int) $m[1];
        $period = $hour < 12 ? 'ص' : 'م';
        $hour12 = $hour % 12 === 0 ? 12 : $hour % 12;

        return $hour12 . ':' . $m[2] . ' ' . $period;
    }

    /**
     * Generate an Excel template for a given import type.
     */
    public function generateTemplate(string $type): string
    {
        $tempPath = storage_path('app/template_' . $type . '_' . Str::random(8) . '.xlsx');

        switch ($type) {
            case 'students':
                $headers = ['الاسم', 'الكود الجامعي', 'الفرقة', 'التخصص', 'المادة', 'الإيميل'];
                $example = ['أحمد محمد علي', '20240001', 'الثالثة', 'حاسب', 'CS301', 'ahmed@univ.edu'];
                break;

            case 'schedule':
                $headers = ['المادة', 'كود المادة', 'النوع', 'الفرقة', 'التخصص', 'اليوم', 'من', 'إلى', 'القاعة'];
                $example = ['قواعد بيانات', 'CS301', 'محاضرة', '3،4', 'عام', 'السبت', '09:00', '11:00', 'مدرج A'];
                break;

            default:
                throw new ApiException(__('app.unknown_import_type'), 'UNKNOWN_IMPORT_TYPE', 404);
        }

        ExcelExport::write($tempPath, $headers, [$example]);

        return $tempPath;
    }

    /**
     * Read rows from an uploaded XLSX or CSV file.
     */
    public function readRows(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $path = $file->getRealPath();

        if ($extension === 'csv' || $extension === 'txt') {
            return $this->readCsv($path);
        } elseif ($extension === 'xlsx') {
            return $this->readXlsx($path);
        }

        throw new ApiException(__('app.invalid_file_type'), 'INVALID_FILE_TYPE', 422);
    }

    protected function readCsv(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false || trim($content) === '') {
            throw new ApiException(__('app.empty_import_file'), 'EMPTY_FILE', 422);
        }

        // Try detecting encoding: UTF-8 vs Windows-1256
        if (!mb_check_encoding($content, 'UTF-8')) {
            $converted = @iconv('WINDOWS-1256', 'UTF-8//IGNORE', $content);
            if ($converted !== false) {
                $content = $converted;
            }
        }

        // Strip UTF-8 BOM
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        $tempFile = storage_path('app/temp_csv_' . Str::random(8) . '.csv');
        file_put_contents($tempFile, $content);

        $handle = fopen($tempFile, 'r');
        $rows = [];
        $headers = null;
        $rowNum = 1;

        while (($data = fgetcsv($handle, 10000, ',')) !== false) {
            $filtered = array_filter($data, fn($v) => trim($v ?? '') !== '');
            if (empty($filtered)) {
                $rowNum++;
                continue;
            }

            if ($headers === null) {
                $headers = array_map(fn($h) => $this->normalizeHeader((string)$h), $data);
            } else {
                $row = ['_row' => $rowNum];
                foreach ($headers as $idx => $key) {
                    if ($key) {
                        $row[$key] = isset($data[$idx]) ? trim((string)$data[$idx]) : '';
                    }
                }
                $rows[] = $row;
            }
            $rowNum++;
        }

        fclose($handle);
        @unlink($tempFile);

        return $rows;
    }

    protected function cellToString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            // Excel time-only cells use 1899-12-30/31 or 1900-01-01 epoch
            if ((int)$value->format('Y') <= 1900) {
                return $value->format('H:i');
            }
            return $value->format('H:i') !== '00:00'
                ? $value->format('Y-m-d H:i')
                : $value->format('Y-m-d');
        }
        if ($value instanceof \DateInterval) {
            return sprintf('%02d:%02d', $value->h, $value->i);
        }
        if ($value instanceof \BackedEnum) {
            return trim((string)$value->value);
        }
        return trim((string)$value);
    }

    protected function readXlsx(string $path): array
    {
        $reader = new XlsxReader();
        $reader->open($path);

        $rows = [];
        $headers = null;
        $rowNum = 1;

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $spoutRow) {
                $cells = $spoutRow->toArray();

                $filtered = array_filter($cells, fn($v) => $this->cellToString($v) !== '');
                if (empty($filtered)) {
                    $rowNum++;
                    continue;
                }

                if ($headers === null) {
                    $headers = array_map(fn($h) => $this->normalizeHeader($this->cellToString($h)), $cells);
                } else {
                    $row = ['_row' => $rowNum];
                    foreach ($headers as $idx => $key) {
                        if ($key) {
                            $row[$key] = isset($cells[$idx]) ? $this->cellToString($cells[$idx]) : '';
                        }
                    }
                    $rows[] = $row;
                }
                $rowNum++;
            }
            break; // First sheet only
        }

        $reader->close();
        return $rows;
    }

    protected function normalizeHeader(string $header): string
    {
        $raw = trim($header);
        $norm = ArabicHelper::normalizeArabic($raw);

        $map = [
            'الكود الجامعي' => 'university_id',
            'الكود الجامعي' => 'university_id',
            'كود الطالب' => 'university_id',
            'رقم الجلوس' => 'university_id',
            'university_id' => 'university_id',
            'id' => 'university_id',

            'الاسم' => 'name',
            'اسم الطالب' => 'name',
            'الاسم بالكامل' => 'name',
            'الاسم بالكامل (بالعربي)' => 'name',
            'name' => 'name',

            'الفرقة' => 'academic_level',
            'الفرقه' => 'academic_level',
            'الفرقة الدراسية' => 'academic_level',
            'الفرقه الدراسيه' => 'academic_level',
            'المستوى' => 'academic_level',
            'المستوي' => 'academic_level',
            'السنة' => 'academic_level',
            'السنه' => 'academic_level',
            'academic_level' => 'academic_level',
            'level' => 'academic_level',
            'year' => 'academic_level',

            'التخصص' => 'specialization',
            'القسم' => 'specialization',
            'القسم / التخصص' => 'specialization',
            'القسم/التخصص' => 'specialization',
            'الشعبة' => 'specialization',
            'الشعبه' => 'specialization',
            'specialization' => 'specialization',
            'department' => 'specialization',

            'المادة' => 'course_name',
            'الماده' => 'course_name',
            'اسم المادة' => 'course_name',
            'اسم الماده' => 'course_name',
            'course' => 'course_name',
            'course_name' => 'course_name',

            'كود المادة' => 'course_code',
            'كود الماده' => 'course_code',
            'الكود' => 'course_code',
            'course_code' => 'course_code',
            'code' => 'course_code',

            'الصورة الشخصية' => 'photo_url',
            'الصورة الشخصية (صورة للوش بس)' => 'photo_url',
            'الصورة' => 'photo_url',
            'photo' => 'photo_url',
            'photo_url' => 'photo_url',

            'رقم الموبايل' => 'phone',
            'رقم الموبايل (اختياري)' => 'phone',
            'الموبايل' => 'phone',
            'phone' => 'phone',

            'الموافقة' => 'consent',
            'timestamp' => 'submitted_at',
            'الطابع الزمني' => 'submitted_at',

            'الإيميل' => 'email',
            'الايميل' => 'email',
            'البريد الإلكتروني' => 'email',
            'البريد الالكتروني' => 'email',
            'email' => 'email',

            'النوع' => 'type',
            'نوع الحصة' => 'type',
            'نوع الحصه' => 'type',
            'type' => 'type',

            'اليوم' => 'weekday',
            'weekday' => 'weekday',
            'day' => 'weekday',

            'من' => 'start_time',
            'وقت البداية' => 'start_time',
            'وقت البدايه' => 'start_time',
            'البداية' => 'start_time',
            'البدايه' => 'start_time',
            'start_time' => 'start_time',
            'from' => 'start_time',

            'إلى' => 'end_time',
            'إلي' => 'end_time',
            'الي' => 'end_time',
            'الى' => 'end_time',
            'وقت النهاية' => 'end_time',
            'وقت النهايه' => 'end_time',
            'النهاية' => 'end_time',
            'النهايه' => 'end_time',
            'end_time' => 'end_time',
            'to' => 'end_time',

            'القاعة' => 'room_name',
            'القاعه' => 'room_name',
            'اسم القاعة' => 'room_name',
            'اسم القاعه' => 'room_name',
            'المعمل' => 'room_name',
            'المدرج' => 'room_name',
            'room' => 'room_name',
            'room_name' => 'room_name',
        ];

        return $map[$raw] ?? ($map[$norm] ?? strtolower($raw));
    }

    /**
     * Split a delimited Arabic/English list without breaking words that contain spaces or the letter 'و'.
     * Supports Arabic/English commas, semicolons, slashes, '+', '&', and standalone ' و ' conjunctions.
     */
    protected function splitList(string $raw): array
    {
        $parts = preg_split('/[،,;\/+&]+|\s+و\s+/u', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter(array_map('trim', $parts), fn($p) => $p !== ''));
    }

    /**
     * Parse level representation (word or digit, or list).
     */
    public function parseLevel(string $raw): ?int
    {
        $raw = ArabicHelper::normalizeArabic($raw);
        $raw = ArabicHelper::normalizeDigits($raw);
        $raw = mb_strtolower(trim($raw));
        $raw = preg_replace('/^(?:ال)?(?:فرقه|سنه|مستوي)\s+/u', '', $raw);
        $raw = trim($raw);

        if (is_numeric($raw)) {
            $val = (int)$raw;
            return ($val >= 1 && $val <= 7) ? $val : null;
        }

        $words = [
            'الاولى' => 1, 'الاولي' => 1, 'اولى' => 1, 'اولي' => 1, 'الاول' => 1, 'اول' => 1, 'الاوله' => 1, 'اوله' => 1,
            'الثانية' => 2, 'ثانية' => 2, 'تانية' => 2, 'الثاني' => 2, 'الثانيه' => 2, 'ثانيه' => 2, 'تانيه' => 2, 'تاني' => 2,
            'الثالثة' => 3, 'ثالثة' => 3, 'تالتة' => 3, 'الثالث' => 3, 'الثالثه' => 3, 'ثالثه' => 3, 'تالثه' => 3, 'تالته' => 3, 'تالت' => 3,
            'الرابعة' => 4, 'رابعة' => 4, 'الرابع' => 4, 'الرابعه' => 4, 'رابعه' => 4, 'رابع' => 4,
            'الخامسة' => 5, 'خامسة' => 5, 'الخامس' => 5, 'الخامسه' => 5, 'خامسه' => 5, 'خامس' => 5,
            'السادسة' => 6, 'سادسة' => 6, 'السادس' => 6, 'السادسه' => 6, 'سادسه' => 6, 'سادس' => 6,
            'السابعة' => 7, 'سابعة' => 7, 'السابع' => 7, 'السابعه' => 7, 'سابعه' => 7, 'سابع' => 7,
        ];

        return $words[$raw] ?? null;
    }

    public function parseLevelsList(string $raw): array
    {
        $parts = $this->splitList($raw);
        $levels = [];
        foreach ($parts as $p) {
            $parsed = $this->parseLevel($p);
            if ($parsed !== null) {
                $levels[] = $parsed;
                continue;
            }
            // If space-separated levels like "1 2" or "الأولى الثانية", split on whitespace only if all tokens parse
            $spaceTokens = preg_split('/\s+/u', trim($p), -1, PREG_SPLIT_NO_EMPTY);
            if (count($spaceTokens) > 1) {
                $subParsed = array_map(fn($t) => $this->parseLevel($t), $spaceTokens);
                if (!in_array(null, $subParsed, true)) {
                    foreach ($subParsed as $lv) {
                        $levels[] = $lv;
                    }
                }
            }
        }
        return array_values(array_unique($levels));
    }

    public function parseTime(string $timeStr): ?string
    {
        $timeStr = ArabicHelper::normalizeUniversityId(trim($timeStr));
        if ($timeStr === '') return null;

        // Excel fractional day or serial datetime (e.g. 0.375 or 1.375 = 09:00)
        if (is_numeric($timeStr)) {
            $num = (float)$timeStr;
            $frac = $num - floor($num);
            if (($num >= 0 && $num < 1) || $frac > 0) {
                $totalMinutes = (int)round($frac * 1440);
                $h = intdiv($totalMinutes, 60) % 24;
                $m = $totalMinutes % 60;
                return sprintf('%02d:%02d', $h, $m);
            }
            return null;
        }

        // Strip leading date if cell was formatted as "YYYY-MM-DD HH:MM"
        if (preg_match('/^\d{4}-\d{2}-\d{2}\s+(.+)$/', $timeStr, $mDate)) {
            $timeStr = trim($mDate[1]);
        }

        // Check if format like "10:00 ص" or "10:00 م"
        $isPm = false;
        if (preg_match('/(م|pm)/ui', $timeStr)) {
            $isPm = true;
        }
        $clean = preg_replace('/[^0-9:]/', '', $timeStr);
        $parts = explode(':', $clean);
        if (count($parts) < 2) return null;

        $h = (int)$parts[0];
        $m = (int)$parts[1];

        if ($isPm && $h < 12) {
            $h += 12;
        }
        if ($h < 0 || $h > 23 || $m < 0 || $m > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $h, $m);
    }

    public function parseWeekday(string $raw): ?string
    {
        $raw = ArabicHelper::normalizeArabic(strtolower(trim($raw)));
        $raw = preg_replace('/^يوم\s+/u', '', $raw);

        $map = [
            'sat' => 'sat', 'السبت' => 'sat',
            'sun' => 'sun', 'الاحد' => 'sun', 'الأحد' => 'sun',
            'mon' => 'mon', 'الاثنين' => 'mon', 'الإثنين' => 'mon',
            'tue' => 'tue', 'الثلاثاء' => 'tue',
            'wed' => 'wed', 'الاربعاء' => 'wed', 'الأربعاء' => 'wed',
            'thu' => 'thu', 'الخميس' => 'thu',
            'fri' => 'fri', 'الجمعة' => 'fri', 'الجمعه' => 'fri',
        ];

        return $map[$raw] ?? null;
    }

    /**
     * Import Students from uploaded file.
     */
    public function importStudents(UploadedFile $file, bool $dryRun = false, ?CourseOffering $explicitOffering = null): array
    {
        $rows = $this->readRows($file);
        if (empty($rows)) {
            throw new ApiException(__('app.empty_import_file'), 'EMPTY_FILE', 422);
        }

        $currentTerm = AcademicTerm::current();

        $errors = [];
        $warnings = [];

        $departmentsMap = Department::all()->keyBy(fn($d) => ArabicHelper::normalizeArabic($d->name));
        $coursesMap = Course::all()->keyBy(fn($c) => ArabicHelper::normalizeArabic($c->code ?: $c->name));

        $newDepartmentsToCreate = [];
        $seenUniversityIds = [];

        $studentsToUpsert = [];
        $explicitCourseNamesPerRow = [];
        $levelChangesCount = 0;

        foreach ($rows as $row) {
            $rowNum = $row['_row'];

            $rawCode = $row['university_id'] ?? '';
            $normCode = ArabicHelper::normalizeUniversityId($rawCode);
            $name = trim($row['name'] ?? '');
            $rawLevel = $row['academic_level'] ?? '';
            $specRaw = trim($row['specialization'] ?? '');
            $email = trim($row['email'] ?? '');
            $coursesRaw = trim($row['course_name'] ?? '');
            $photoRaw = trim($row['photo_url'] ?? '');

            if (!$normCode) {
                $errors[] = "السطر {$rowNum}: الكود الجامعي مطلوب ومينفعش تسيبه فاضي.";
                continue;
            }

            if (isset($seenUniversityIds[$normCode])) {
                $errors[] = "السطر {$rowNum}: الكود الجامعي '{$normCode}' مكرر في الملف (ظهر أول مرة في السطر {$seenUniversityIds[$normCode]}).";
                continue;
            }
            $seenUniversityIds[$normCode] = $rowNum;

            if (!$name) {
                $errors[] = "السطر {$rowNum}: اسم الطالب مطلوب.";
                continue;
            }

            $level = $this->parseLevel($rawLevel);
            if ($level === null) {
                $errors[] = "السطر {$rowNum}: الفرقة الدراسية '{$rawLevel}' غير صحيحة، لازم رقم (1-7) أو اسم الفرقة.";
                continue;
            }

            // Specialization
            $specNorm = ArabicHelper::normalizeArabic($specRaw);
            $departmentId = null;
            if ($specNorm !== '' && !in_array($specNorm, ['عام', 'كل', 'الكل', 'لا يوجد', 'none'])) {
                if (isset($departmentsMap[$specNorm])) {
                    $departmentId = $departmentsMap[$specNorm]->id;
                } else {
                    if (!isset($newDepartmentsToCreate[$specNorm])) {
                        $newDepartmentsToCreate[$specNorm] = [
                            'id' => Str::uuid()->toString(),
                            'name' => $specRaw,
                        ];
                        $warnings[] = "السطر {$rowNum}: هيتم إضافة تخصص جديد '{$specRaw}' — اتأكد إن اسمه مطابق تماماً لاسم التخصص في شيت الجدول، وإلا الطالب مش هيتسجل في المواد تلقائياً.";
                    }
                    $departmentId = $newDepartmentsToCreate[$specNorm]['id'];
                }
            }

            $studentsToUpsert[] = [
                'row_num' => $rowNum,
                'university_id' => $normCode,
                'name' => $name,
                'email' => $email ?: null,
                'academic_level' => $level,
                'department_id' => $departmentId,
                'courses_raw' => $coursesRaw,
                'photo_url' => $photoRaw,
            ];
        }

        if (!empty($errors)) {
            return [
                'has_errors' => true,
                'message' => __('app.import_validation_failed'),
                'errors' => $errors,
                'warnings' => $warnings,
                'total_rows' => count($rows),
            ];
        }

        // Check level changes
        $existingStudents = Student::whereIn('university_id', array_column($studentsToUpsert, 'university_id'))
            ->get()
            ->keyBy('university_id');

        foreach ($studentsToUpsert as $s) {
            if (isset($existingStudents[$s['university_id']])) {
                if ($existingStudents[$s['university_id']]->academic_level !== $s['academic_level']) {
                    $levelChangesCount++;
                }
            }
        }

        if ($dryRun) {
            return [
                'has_errors' => false,
                'dry_run' => true,
                'message' => __('app.import_dry_run_success'),
                'total_rows' => count($rows),
                'new_students' => count($studentsToUpsert) - count($existingStudents),
                'updated_students' => count($existingStudents),
                'level_changes_count' => $levelChangesCount,
                'photos_in_file' => count(array_filter(array_column($studentsToUpsert, 'photo_url'))),
                'warnings' => $warnings,
                'errors' => [],
            ];
        }

        // Perform actual DB transaction
        DB::transaction(function () use (
            $newDepartmentsToCreate,
            $studentsToUpsert,
            $existingStudents,
            $explicitOffering,
            $currentTerm,
            $coursesMap
        ) {
            // 1. Create new departments
            foreach ($newDepartmentsToCreate as $deptData) {
                Department::create($deptData);
            }

            // 2. Upsert students
            foreach ($studentsToUpsert as $item) {
                $student = $existingStudents[$item['university_id']] ?? null;
                if ($student) {
                    $student->update([
                        'name' => $item['name'],
                        'email' => $item['email'] ?: $student->email,
                        'academic_level' => $item['academic_level'],
                        'department_id' => $item['department_id'],
                    ]);
                } else {
                    $student = Student::create([
                        'id' => Str::uuid()->toString(),
                        'university_id' => $item['university_id'],
                        'name' => $item['name'],
                        'email' => $item['email'],
                        'academic_level' => $item['academic_level'],
                        'department_id' => $item['department_id'],
                        'enrollment_status' => 'active',
                    ]);
                }

                // If explicit offering provided (from POST /courses/{offering}/students/import)
                if ($explicitOffering) {
                    $exists = OfferingEnrollment::withTrashed()
                        ->where('student_id', $student->id)
                        ->where('offering_id', $explicitOffering->id)
                        ->first();

                    if ($exists) {
                        $exists->restore();
                        $exists->update(['status' => 'confirmed', 'source' => 'manual']);
                    } else {
                        OfferingEnrollment::create([
                            'id' => Str::uuid()->toString(),
                            'student_id' => $student->id,
                            'offering_id' => $explicitOffering->id,
                            'status' => 'confirmed',
                            'source' => 'manual',
                        ]);
                    }
                }

                // If course specified in the row, enroll manually
                if ($item['courses_raw'] && $currentTerm) {
                    $allCourses = Course::all();
                    $cTokens = $this->splitList($item['courses_raw']);
                    foreach ($cTokens as $cToken) {
                        $normToken = mb_strtolower(ArabicHelper::normalizeArabic(trim($cToken)));
                        $course = $allCourses->first(function ($c) use ($normToken) {
                            $codeMatch = $c->code && mb_strtolower(ArabicHelper::normalizeArabic($c->code)) === $normToken;
                            $nameMatch = $c->name && mb_strtolower(ArabicHelper::normalizeArabic($c->name)) === $normToken;
                            return $codeMatch || $nameMatch;
                        });

                        if ($course) {
                            $offering = CourseOffering::where('course_id', $course->id)
                                ->where('term_id', $currentTerm->id)
                                ->first();

                            if ($offering) {
                                $exists = OfferingEnrollment::withTrashed()
                                    ->where('student_id', $student->id)
                                    ->where('offering_id', $offering->id)
                                    ->first();

                                if ($exists) {
                                    $exists->restore();
                                    $exists->update(['status' => 'confirmed', 'source' => 'manual']);
                                } else {
                                    OfferingEnrollment::create([
                                        'id' => Str::uuid()->toString(),
                                        'student_id' => $student->id,
                                        'offering_id' => $offering->id,
                                        'status' => 'confirmed',
                                        'source' => 'manual',
                                    ]);
                                }
                            }
                        }
                    }
                }

                // 3. Auto-sync enrollments for the student
                $this->enrollmentSync->syncStudent($student->fresh());
            }
        });

        // Download student photos (best effort; never fail the whole import)
        $photoStats = ['downloaded' => 0, 'failed' => 0];
        foreach ($studentsToUpsert as $item) {
            if (empty($item['photo_url'])) {
                continue;
            }
            $student = Student::where('university_id', $item['university_id'])->first();
            if (!$student) {
                continue;
            }
            $saved = $this->downloadStudentPhoto($item['photo_url'], $item['university_id']);
            if ($saved) {
                $student->update(['photo_path' => $saved]);
                $photoStats['downloaded']++;
            } else {
                $photoStats['failed']++;
                if ($this->lastPhotoFailure === 'private') {
                    $photoStats['private'] = ($photoStats['private'] ?? 0) + 1;
                }
                $warnings[] = "السطر {$item['row_num']}: ما قدرناش ننزل صورة الطالب '{$item['name']}' — الطالب دخل عادي من غير صورة. اتأكد إن رابط الصورة مفتوح وإن فيه نت وقت الاستيراد.";
            }
        }
        if ($photoStats['downloaded'] || $photoStats['failed']) {
            $warnings[] = "الصور: نجح تنزيل {$photoStats['downloaded']} صورة" . ($photoStats['failed'] ? " وفشل {$photoStats['failed']}" : '') . '.';
        }
        if (!empty($photoStats['private'])) {
            $warnings[] = 'سبب فشل الصور: ملفات الصور على Google Drive مش مفتوحة للبرنامج (درايف بيطلب تسجيل دخول). الحل مرة واحدة: افتح Google Drive، روح لمجلد صور الفورم (اللي فيه صور الطلاب المرفوعة)، دوس كليك يمين على المجلد واختار مشاركة، وغيّر الوصول العام إلى «أي شخص لديه الرابط» بصلاحية عارض، وبعدين ارفع شيت الطلاب تاني هنا وهتنزل الصور كلها.';
        }

        return [
            'has_errors' => false,
            'dry_run' => false,
            'message' => __('app.import_completed'),
            'total_rows' => count($rows),
            'new_students' => count($studentsToUpsert) - count($existingStudents),
            'updated_students' => count($existingStudents),
            'level_changes_count' => $levelChangesCount,
            'photos_downloaded' => $photoStats['downloaded'],
            'photos_failed' => $photoStats['failed'],
            'warnings' => $warnings,
            'errors' => [],
        ];
    }


    /**
     * Download a student photo from a Google Drive / direct image URL.
     * Returns the storage-relative path, or null on any failure.
     */
    protected function downloadStudentPhoto(string $url, string $universityId): ?string
    {
        $this->lastPhotoFailure = null;
        $candidates = $this->photoDownloadCandidates($url);
        if (!$candidates) {
            return null;
        }
        foreach ($candidates as $downloadUrl) {
            $saved = $this->fetchAndSavePhoto($downloadUrl, $universityId);
            if ($saved) {
                return $saved;
            }
            if ($this->lastPhotoFailure === 'private') {
                break; // every Drive endpoint will ask for sign-in too
            }
        }
        return null;
    }

    /** Direct-download URL first, then the Drive thumbnail endpoint as a fallback. */
    protected function photoDownloadCandidates(string $url): array
    {
        $downloadUrl = $this->driveDownloadUrl($url);
        if (!$downloadUrl) {
            return [];
        }
        $candidates = [$downloadUrl];
        if (preg_match('#[?&]id=([A-Za-z0-9_-]{10,})#', $downloadUrl, $m)) {
            $candidates[] = 'https://drive.google.com/thumbnail?id=' . $m[1] . '&sz=w1000';
        }
        return $candidates;
    }

    protected function fetchAndSavePhoto(string $downloadUrl, string $universityId): ?string
    {
        try {
            $httpOptions = [
                'method' => 'GET',
                'timeout' => 20,
                'follow_location' => 1,
                'max_redirects' => 5,
                'header' => "User-Agent: Mozilla/5.0\r\n",
                'ignore_errors' => true,
            ];
            $proxy = getenv('https_proxy') ?: getenv('HTTPS_PROXY') ?: getenv('http_proxy') ?: getenv('HTTP_PROXY');
            if ($proxy) {
                $parts = parse_url($proxy);
                if (!empty($parts['host'])) {
                    $httpOptions['proxy'] = 'tcp://' . $parts['host'] . ':' . ($parts['port'] ?? 3128);
                    $httpOptions['request_fulluri'] = true;
                    if (!empty($parts['user'])) {
                        $auth = base64_encode(urldecode($parts['user']) . ':' . urldecode($parts['pass'] ?? ''));
                        $httpOptions['header'] .= "Proxy-Authorization: Basic {$auth}\r\n";
                    }
                }
            }
            $context = stream_context_create([
                'http' => $httpOptions,
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            // Read in chunks so a Drive sign-in page (huge HTML) aborts immediately
            $stream = @fopen($downloadUrl, 'rb', false, $context);
            if (!$stream) {
                return null;
            }
            $content = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $content .= $chunk;
                if (strlen($content) <= 131072
                    && str_contains(substr($content, 0, 4096), 'accounts.google.com')) {
                    fclose($stream);
                    $this->lastPhotoFailure = 'private';
                    return null;
                }
                if (strlen($content) > 10 * 1024 * 1024) {
                    fclose($stream);
                    return null;
                }
            }
            fclose($stream);
        } catch (\Throwable) {
            return null;
        }

        if (strlen($content) < 100) {
            return null;
        }

        $info = @getimagesizefromstring($content);
        if ($info === false) {
            return null;
        }
        $extensions = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_WEBP => 'webp',
        ];
        $ext = $extensions[$info[2]] ?? null;
        if (!$ext) {
            return null;
        }

        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '_', $universityId);
        $relative = "student-photos/{$safeCode}.{$ext}";
        $dir = storage_path('app/student-photos');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // Remove older photo with a different extension
        foreach (glob($dir . '/' . $safeCode . '.*') ?: [] as $old) {
            if (basename($old) !== basename($relative)) {
                @unlink($old);
            }
        }
        if (file_put_contents(storage_path('app/' . $relative), $content) === false) {
            return null;
        }
        return $relative;
    }

    protected function driveDownloadUrl(string $url): ?string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }
        // Google Drive share links -> direct download
        if (preg_match('#drive\.google\.com/file/d/([A-Za-z0-9_-]+)#', $url, $m)
            || preg_match('#drive\.google\.com/open\?id=([A-Za-z0-9_-]+)#', $url, $m)
            || preg_match('#[?&]id=([A-Za-z0-9_-]{10,})#', $url, $m) && str_contains($url, 'drive.google.com')) {
            return 'https://drive.google.com/uc?export=download&id=' . $m[1];
        }
        if (str_contains($url, 'drive.google.com') || str_contains($url, 'docs.google.com')) {
            return null;
        }
        return $url;
    }

    /**
     * Import Course Enrollments for an offering.
     */
    public function importEnrollments(UploadedFile $file, CourseOffering $offering, bool $dryRun = false): array
    {
        return $this->importStudents($file, $dryRun, $offering);
    }

    /**
     * Import Academic Schedule rules.
     */
    public function importSchedule(UploadedFile $file, bool $dryRun = false, ?string $termId = null): array
    {
        $rows = $this->readRows($file);
        if (empty($rows)) {
            throw new ApiException(__('app.empty_import_file'), 'EMPTY_FILE', 422);
        }

        $term = $termId ? AcademicTerm::findOrFail($termId) : AcademicTerm::current();
        if (!$dryRun && !$term) {
            throw new ApiException(__('app.no_current_term'), 'NO_CURRENT_TERM', 422);
        }

        $owner = User::first();
        if (!$dryRun && !$owner) {
            throw new ApiException('لازم تكمل إعداد حساب الدكتور الأول.', 'OWNER_NOT_SETUP', 422);
        }

        $errors = [];
        $warnings = [];

        $departmentsMap = Department::all()->keyBy(fn($d) => ArabicHelper::normalizeArabic($d->name));
        $roomsMap = Room::all()->keyBy(fn($r) => ArabicHelper::normalizeArabic($r->name));
        $allCourses = Course::all();
        $coursesByCode = $allCourses->filter(fn($c) => !empty($c->code))
            ->keyBy(fn($c) => mb_strtolower(ArabicHelper::normalizeArabic($c->code)));
        $coursesByName = $allCourses->filter(fn($c) => !empty($c->name))
            ->keyBy(fn($c) => mb_strtolower(ArabicHelper::normalizeArabic($c->name)));

        $newDepartmentsToCreate = [];
        $newRoomsToCreate = [];
        $newCoursesToCreate = [];

        $slotsToCreate = [];

        foreach ($rows as $row) {
            $rowNum = $row['_row'];

            $courseName = trim($row['course_name'] ?? '');
            $courseCode = trim($row['course_code'] ?? '');
            $typeRaw = strtolower(trim($row['type'] ?? ''));
            $levelRaw = trim($row['academic_level'] ?? '');
            $specRaw = trim($row['specialization'] ?? '');
            $weekdayRaw = trim($row['weekday'] ?? '');
            $startRaw = trim($row['start_time'] ?? '');
            $endRaw = trim($row['end_time'] ?? '');
            $roomRaw = trim($row['room_name'] ?? '');

            if (!$courseName && !$courseCode) {
                $errors[] = "السطر {$rowNum}: اسم المادة أو كود المادة مطلوب.";
                continue;
            }

            // Type
            $normType = ArabicHelper::normalizeArabic($typeRaw);
            $type = match (true) {
                in_array($normType, ['محاضره', 'محاضرة', 'lecture', 'محاضره/سكشن']) => 'lecture',
                in_array($normType, ['سكشن', 'section']) => 'section',
                in_array($normType, ['معمل', 'lab']) => 'lab',
                default => null,
            };
            if (!$type) {
                $errors[] = "السطر {$rowNum}: النوع غير صحيح (محاضرة / سكشن / معمل).";
                continue;
            }

            // Levels
            $levels = $this->parseLevelsList($levelRaw);
            if (empty($levels)) {
                $errors[] = "السطر {$rowNum}: الفرقة الدراسية مطلوبة (مثلاً: 3 أو 3،4 أو الثالثة).";
                continue;
            }

            // Weekday
            $weekday = $this->parseWeekday($weekdayRaw);
            if (!$weekday) {
                $errors[] = "السطر {$rowNum}: اليوم '{$weekdayRaw}' غير صحيح (السبت..الجمعة).";
                continue;
            }

            // Times
            $startTime = $this->parseTime($startRaw);
            $endTime = $this->parseTime($endRaw);
            if (!$startTime || !$endTime) {
                $errors[] = "السطر {$rowNum}: وقت البداية أو النهاية غير صحيح (مثال: 09:00 إلى 11:00).";
                continue;
            }
            if ($endTime <= $startTime) {
                $errors[] = "السطر {$rowNum}: وقت النهاية لازم يكون بعد وقت البداية.";
                continue;
            }

            if (!$roomRaw) {
                $errors[] = "السطر {$rowNum}: اسم القاعة مطلوب.";
                continue;
            }

            // Course resolve / warn
            $cCodeKey = $courseCode !== '' ? mb_strtolower(ArabicHelper::normalizeArabic($courseCode)) : '';
            $cNameKey = $courseName !== '' ? mb_strtolower(ArabicHelper::normalizeArabic($courseName)) : '';
            $cKey = $cCodeKey ?: $cNameKey;
            $existingCourse = ($cCodeKey !== '' ? ($coursesByCode[$cCodeKey] ?? null) : null)
                ?? ($cNameKey !== '' ? ($coursesByName[$cNameKey] ?? null) : null);

            $courseId = null;
            if ($existingCourse) {
                $courseId = $existingCourse->id;
            } else {
                if (!isset($newCoursesToCreate[$cKey])) {
                    $newCoursesToCreate[$cKey] = [
                        'id' => Str::uuid()->toString(),
                        'name' => $courseName ?: $courseCode,
                        'code' => $courseCode ?: null,
                    ];
                    $warnings[] = "السطر {$rowNum}: هيتم إضافة مادة جديدة '{$courseName}'.";
                }
                $courseId = $newCoursesToCreate[$cKey]['id'];
            }

            // Room resolve / warn
            $rKey = ArabicHelper::normalizeArabic($roomRaw);
            $roomId = null;
            if (isset($roomsMap[$rKey])) {
                $roomId = $roomsMap[$rKey]->id;
            } else {
                if (!isset($newRoomsToCreate[$rKey])) {
                    $newRoomsToCreate[$rKey] = [
                        'id' => Str::uuid()->toString(),
                        'name' => $roomRaw,
                    ];
                    $warnings[] = "السطر {$rowNum}: هيتم إضافة قاعة جديدة '{$roomRaw}'.";
                }
                $roomId = $newRoomsToCreate[$rKey]['id'];
            }

            // Specializations resolve / warn
            $deptIds = [];
            $specNorm = ArabicHelper::normalizeArabic($specRaw);
            if ($specNorm !== '' && !in_array($specNorm, ['عام', 'كل', 'الكل', 'لا يوجد', 'none'])) {
                $specs = $this->splitList($specRaw);
                foreach ($specs as $sItem) {
                    $sNorm = ArabicHelper::normalizeArabic($sItem);
                    if ($sNorm === '' || in_array($sNorm, ['عام', 'كل', 'الكل', 'لا يوجد', 'none'])) continue;

                    if (isset($departmentsMap[$sNorm])) {
                        $deptIds[] = $departmentsMap[$sNorm]->id;
                    } else {
                        if (!isset($newDepartmentsToCreate[$sNorm])) {
                            $newDepartmentsToCreate[$sNorm] = [
                                'id' => Str::uuid()->toString(),
                                'name' => $sItem,
                            ];
                            $warnings[] = "السطر {$rowNum}: هيتم إضافة تخصص جديد '{$sItem}'.";
                        }
                        $deptIds[] = $newDepartmentsToCreate[$sNorm]['id'];
                    }
                }
            }

            $slotsToCreate[] = [
                'row_num' => $rowNum,
                'course_id' => $courseId,
                'type' => $type,
                'academic_levels' => $levels,
                'department_ids' => array_values(array_unique($deptIds)),
                'weekday' => $weekday,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'room_id' => $roomId,
                'room_name' => $roomRaw,
                'course_name' => $courseName ?: $courseCode,
            ];
        }

        // Check internal schedule overlaps in the file
        for ($i = 0; $i < count($slotsToCreate); $i++) {
            for ($j = $i + 1; $j < count($slotsToCreate); $j++) {
                $s1 = $slotsToCreate[$i];
                $s2 = $slotsToCreate[$j];

                if ($s1['weekday'] === $s2['weekday']) {
                    // Check time overlap: s1.start < s2.end && s1.end > s2.start
                    if ($s1['start_time'] < $s2['end_time'] && $s1['end_time'] > $s2['start_time']) {
                        // If same course, room, start, end: warn user to merge
                        if ($s1['course_id'] === $s2['course_id'] && $s1['room_id'] === $s2['room_id'] && $s1['start_time'] === $s2['start_time'] && $s1['end_time'] === $s2['end_time']) {
                            $errors[] = "السطر {$s2['row_num']}: مكرر لنفس ميعاد السطر {$s1['row_num']}. ادمج الفرق أو التخصصات في نفس السطر.";
                        } else {
                            $errors[] = "السطر {$s2['row_num']}: عندك موعد تاني يوم " . ArabicHelper::weekdayLabel($s1['weekday']) . " في نفس التوقيت ({$this->time12($s1['start_time'])} إلى {$this->time12($s1['end_time'])}) للسطر {$s1['row_num']}. غيّر الوقت أو القاعة.";
                        }
                    }
                }
            }
        }

        // Check overlaps against existing schedule rules in the same term
        if ($term && empty($errors)) {
            $existingRules = ScheduleRule::with(['offering.course', 'room'])
                ->whereHas('offering', fn($q) => $q->where('term_id', $term->id))
                ->whereNull('deleted_at')
                ->get();

            foreach ($slotsToCreate as $s) {
                foreach ($existingRules as $ex) {
                    if ($ex->weekday !== $s['weekday']) {
                        continue;
                    }
                    if (!($ex->start_time < $s['end_time'] && $ex->end_time > $s['start_time'])) {
                        continue;
                    }
                    $sameRoom = $ex->room_id === $s['room_id'];
                    $sameInstructor = $owner && $ex->instructor_id === $owner->id;
                    if (!$sameRoom && !$sameInstructor) {
                        continue;
                    }

                    $dayLabel = ArabicHelper::weekdayLabel($s['weekday']);
                    $exCourse = $ex->offering?->course?->name ?? '';
                    if ($dryRun) {
                        $warnings[] = "السطر {$s['row_num']}: الموعد بيتعارض مع موعد حالي يوم {$dayLabel} ({$this->time12($ex->start_time)} إلى {$this->time12($ex->end_time)} - {$exCourse}).";
                    } else {
                        $errors[] = "السطر {$s['row_num']}: عندك موعد تاني يوم {$dayLabel} في نفس التوقيت ({$this->time12($ex->start_time)} إلى {$this->time12($ex->end_time)} - {$exCourse}). غيّر الوقت أو القاعة.";
                    }
                    break;
                }
            }
        }

        if (!empty($errors)) {
            return [
                'has_errors' => true,
                'message' => __('app.import_validation_failed'),
                'errors' => $errors,
                'warnings' => $warnings,
                'total_rows' => count($rows),
            ];
        }

        if ($dryRun) {
            return [
                'has_errors' => false,
                'dry_run' => true,
                'message' => __('app.import_dry_run_success'),
                'slots_count' => count($slotsToCreate),
                'total_rows' => count($rows),
                'warnings' => $warnings,
                'errors' => [],
            ];
        }

        // Execute Transaction
        DB::transaction(function () use (
            $newDepartmentsToCreate,
            $newRoomsToCreate,
            $newCoursesToCreate,
            $slotsToCreate,
            $term,
            $owner
        ) {
            foreach ($newDepartmentsToCreate as $d) {
                Department::create($d);
            }
            foreach ($newRoomsToCreate as $r) {
                Room::create($r);
            }
            foreach ($newCoursesToCreate as $c) {
                Course::create($c);
            }

            foreach ($slotsToCreate as $s) {
                // Ensure CourseOffering exists
                $offering = CourseOffering::firstOrCreate(
                    ['course_id' => $s['course_id'], 'term_id' => $term->id],
                    ['id' => Str::uuid()->toString()]
                );

                $rule = ScheduleRule::create([
                    'id' => Str::uuid()->toString(),
                    'offering_id' => $offering->id,
                    'type' => $s['type'],
                    'instructor_id' => $owner->id,
                    'room_id' => $s['room_id'],
                    'weekday' => $s['weekday'],
                    'start_time' => $s['start_time'],
                    'end_time' => $s['end_time'],
                    'academic_levels' => $s['academic_levels'],
                ]);

                if (!empty($s['department_ids'])) {
                    $rule->departments()->sync($s['department_ids']);
                }

                // Sync offering enrollments
                $this->enrollmentSync->syncOffering($offering);
            }
        });

        return [
            'has_errors' => false,
            'dry_run' => false,
            'message' => __('app.import_completed'),
            'slots_count' => count($slotsToCreate),
            'total_rows' => count($rows),
            'warnings' => $warnings,
            'errors' => [],
        ];
    }
}

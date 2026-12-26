<?php

namespace App\Services;

use App\Models\AcademicTerm;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\User;
use App\Support\ArabicHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ScheduleService
{
    public function __construct(
        private EnrollmentSyncService $enrollmentSync,
    ) {}

    public function createRule(array $data): ScheduleRule
    {
        return DB::transaction(function () use ($data) {
            $owner = User::firstOrFail();

            $data = $this->resolveNamedEntities($data);
            $this->checkConflicts($data);

            $levels = array_values(array_map('intval', $data['academic_levels'] ?? []));

            $rule = ScheduleRule::create([
                'id'              => Str::uuid()->toString(),
                'offering_id'     => $data['offering_id'],
                'type'            => $data['type'],
                'instructor_id'   => $owner->id,
                'room_id'         => $data['room_id'],
                'weekday'         => $data['weekday'],
                'start_time'      => $data['start_time'],
                'end_time'        => $data['end_time'],
                'academic_levels' => $levels,
            ]);

            if (!empty($data['department_ids'])) {
                $rule->departments()->sync($data['department_ids']);
            }

            if ($rule->offering) {
                $this->enrollmentSync->syncOffering($rule->offering);
            }

            return $rule;
        });
    }

    public function updateRule(ScheduleRule $rule, array $data): ScheduleRule
    {
        return DB::transaction(function () use ($rule, $data) {
            $data = $this->resolveNamedEntities($data, $rule);
            $effective = [
                'offering_id' => $rule->offering_id,
                'room_id'     => $data['room_id']    ?? $rule->room_id,
                'weekday'     => $data['weekday']    ?? $rule->weekday,
                'start_time'  => $data['start_time'] ?? $rule->start_time,
                'end_time'    => $data['end_time']   ?? $rule->end_time,
            ];

            if ($effective['end_time'] <= $effective['start_time']) {
                throw ValidationException::withMessages([
                    'end_time' => 'وقت النهاية لازم يكون بعد وقت البداية.',
                ]);
            }

            $this->checkConflicts($effective, $rule->id);

            $updateData = array_intersect_key($data, array_flip([
                'room_id', 'weekday', 'start_time', 'end_time', 'type',
            ]));

            if (array_key_exists('academic_levels', $data)) {
                $updateData['academic_levels'] = array_values(array_map('intval', $data['academic_levels'] ?? []));
            }

            $rule->update($updateData);

            if (array_key_exists('department_ids', $data)) {
                $rule->departments()->sync($data['department_ids'] ?? []);
            }

            if ($rule->offering) {
                $this->enrollmentSync->syncOffering($rule->offering);
            }

            return $rule->fresh();
        });
    }


    /**
     * الإضافة/التعديل اليدوي بيبعت أسماء (مادة/قاعة/تخصص) مش IDs بس.
     * بنحلّها هنا لإنشاء الجديد منها وتطبيق اللي اتكتب بالظبط، بدل
     * مسار الاستيراد اللي كان بيلاقي المادة بالكود ويسيب اسمها القديم
     * فيضيع تعديل الاسم بصمت.
     */
    private function resolveNamedEntities(array $data, ?ScheduleRule $rule = null): array
    {
        if (!empty($data['room_name']) && empty($data['room_id'])) {
            $data['room_id'] = $this->resolveRoom($data['room_name'])->id;
        }

        if (array_key_exists('department_names', $data)) {
            $data['department_ids'] = collect($data['department_names'] ?? [])
                ->map(fn($name) => trim((string) $name))
                ->filter(fn($name) => $name !== '' && !in_array(ArabicHelper::normalizeArabic($name), ['عام', 'كل', 'الكل'], true))
                ->map(fn($name) => $this->resolveDepartment($name)->id)
                ->unique()->values()->all();
        }

        $courseName = trim((string) ($data['course_name'] ?? ''));
        $courseCode = trim((string) ($data['course_code'] ?? ''));

        if ($rule) {
            // تعديل موعد: الاسم/الكود اللي اتكتبوا يتطبقوا على المادة نفسها
            if ($courseName !== '' || array_key_exists('course_code', $data)) {
                $course = $rule->offering?->course;
                if ($course) {
                    $this->applyCourseNameCode($course, $courseName, $courseCode, array_key_exists('course_code', $data));
                }
            }
            return $data;
        }

        if (empty($data['offering_id']) && ($courseName !== '' || $courseCode !== '')) {
            $term = AcademicTerm::current();
            if (!$term) {
                throw ValidationException::withMessages([
                    'course_name' => 'لازم يكون في ترم حالي الأول عشان تضيف موعد.',
                ]);
            }
            $course = $this->resolveCourse($courseName, $courseCode);
            $offering = CourseOffering::firstOrCreate(
                ['course_id' => $course->id, 'term_id' => $term->id],
                ['id' => Str::uuid()->toString()]
            );
            $data['offering_id'] = $offering->id;
        }

        return $data;
    }

    private function resolveCourse(string $name, string $code): Course
    {
        $course = null;
        if ($code !== '') {
            $course = Course::all()->first(
                fn($c) => $c->code && mb_strtolower(ArabicHelper::normalizeArabic($c->code)) === mb_strtolower(ArabicHelper::normalizeArabic($code))
            );
        }
        if (!$course && $name !== '') {
            $course = Course::all()->first(
                fn($c) => mb_strtolower(ArabicHelper::normalizeArabic($c->name)) === mb_strtolower(ArabicHelper::normalizeArabic($name))
            );
        }
        if (!$course) {
            return Course::create([
                'id' => Str::uuid()->toString(),
                'name' => $name !== '' ? $name : $code,
                'code' => $code !== '' ? $code : null,
            ]);
        }
        // مادة موجودة: طبّق الاسم/الكود اللي اتكتبوا بدل تجاهلهم بصمت
        $this->applyCourseNameCode($course, $name, $code, $code !== '');
        return $course;
    }

    private function applyCourseNameCode(Course $course, string $name, string $code, bool $codeProvided): void
    {
        $changes = [];
        if ($name !== '' && $name !== $course->name) {
            $changes['name'] = $name;
        }
        if ($codeProvided) {
            $newCode = $code !== '' ? $code : null;
            if ($newCode !== $course->code) {
                if ($newCode !== null) {
                    $taken = Course::where('id', '!=', $course->id)
                        ->get()
                        ->first(fn($c) => $c->code && mb_strtolower(ArabicHelper::normalizeArabic($c->code)) === mb_strtolower(ArabicHelper::normalizeArabic($newCode)));
                    if ($taken) {
                        throw ValidationException::withMessages([
                            'course_code' => "كود المادة {$newCode} مستخدم لمادة تانية ({$taken->name}). غيّر الكود أو عدّل المادة التانية.",
                        ]);
                    }
                }
                $changes['code'] = $newCode;
            }
        }
        if ($changes) {
            $course->update($changes);
        }
    }

    private function resolveRoom(string $name): Room
    {
        $name = trim($name);
        return Room::all()->first(
            fn($r) => ArabicHelper::normalizeArabic($r->name) === ArabicHelper::normalizeArabic($name)
        ) ?? Room::create(['id' => Str::uuid()->toString(), 'name' => $name]);
    }

    private function resolveDepartment(string $name): Department
    {
        $name = trim($name);
        return Department::all()->first(
            fn($d) => ArabicHelper::normalizeArabic($d->name) === ArabicHelper::normalizeArabic($name)
        ) ?? Department::create(['id' => Str::uuid()->toString(), 'name' => $name]);
    }

    /**
     * Check room and instructor conflicts.
     * A conflict exists when the same room OR the same instructor
     * has an overlapping time on the same weekday in the same term.
     * Identical (course, room, start, end) is allowed (same slot repeated = not a conflict).
     */
    private function arabicDay(string $weekday): string
    {
        return ['sat' => 'السبت', 'sun' => 'الأحد', 'mon' => 'الاثنين', 'tue' => 'الثلاثاء',
            'wed' => 'الأربعاء', 'thu' => 'الخميس', 'fri' => 'الجمعة'][$weekday] ?? $weekday;
    }

    private function time12(?string $time): string
    {
        if (!$time) return '';
        [$h, $m] = array_map('intval', explode(':', substr($time, 0, 5)));
        $suffix = $h >= 12 ? 'م' : 'ص';
        $h12 = $h % 12 === 0 ? 12 : $h % 12;
        return sprintf('%d:%02d %s', $h12, $m, $suffix);
    }

    private function checkConflicts(array $data, ?string $excludeId = null): void
    {
        $weekday    = $data['weekday']    ?? null;
        $startTime  = $data['start_time'] ?? null;
        $endTime    = $data['end_time']   ?? null;
        $roomId     = $data['room_id']    ?? null;
        $offeringId = $data['offering_id'] ?? null;

        if (!$weekday || !$startTime || !$endTime) {
            return;
        }

        $owner  = User::firstOrFail();
        $termId = null;
        if ($offeringId) {
            $termId = \App\Models\CourseOffering::where('id', $offeringId)->value('term_id');
        } elseif ($excludeId) {
            $termId = ScheduleRule::find($excludeId)?->offering?->term_id;
        }

        $baseQ  = ScheduleRule::where('weekday', $weekday)
            ->whereNull('deleted_at')
            ->when($termId, fn($q) => $q->whereHas('offering', fn($oq) => $oq->where('term_id', $termId)))
            ->where(function ($q) use ($startTime, $endTime) {
                // Overlap: existing.start < new.end AND existing.end > new.start
                $q->where('start_time', '<', $endTime)
                  ->where('end_time',   '>',   $startTime);
            });

        if ($excludeId) {
            $baseQ->where('id', '!=', $excludeId);
        }

        // Room conflict
        if ($roomId) {
            $conflict = (clone $baseQ)->where('room_id', $roomId)->first();
            if ($conflict) {
                throw ValidationException::withMessages([
                    'room_id' => __('app.room_conflict', [
                        'room'    => $conflict->room?->name ?? $roomId,
                        'weekday' => $this->arabicDay($weekday),
                        'start'   => $this->time12($conflict->start_time),
                        'end'     => $this->time12($conflict->end_time),
                        'course'  => $conflict->offering?->course?->code ?? '',
                        'type'    => ['lecture' => 'محاضرة', 'section' => 'سكشن', 'lab' => 'معمل'][$conflict->type] ?? $conflict->type,
                    ]),
                ]);
            }
        }

        // Instructor (owner) conflict — only if same term
        $conflict = (clone $baseQ)
            ->where('instructor_id', $owner->id)
            ->first();

        if ($conflict) {
            throw ValidationException::withMessages([
                'weekday' => __('app.instructor_conflict', [
                    'instructor' => $owner->name,
                    'weekday'    => $this->arabicDay($weekday),
                    'start'      => $this->time12($conflict->start_time),
                    'end'        => $this->time12($conflict->end_time),
                ]),
            ]);
        }
    }
}

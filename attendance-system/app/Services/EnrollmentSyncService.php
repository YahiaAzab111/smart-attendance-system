<?php

namespace App\Services;

use App\Models\AcademicTerm;
use App\Models\CourseOffering;
use App\Models\OfferingEnrollment;
use App\Models\ScheduleRule;
use App\Models\Student;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Automatically creates 'auto' confirmed enrollments for a student
 * in the current term's offerings, based on their academic_level
 * and department matching the schedule rules.
 *
 * Rules:
 *   - Student must exist in DB, not be soft-deleted, and have enrollment_status = 'active'.
 *   - Skip if any enrollment exists (even 'removed') — sticky.
 *   - For each offering in the current term, check if the student
 *     matches any schedule slot (level + dept) in that offering.
 *   - If matches, create a confirmed auto enrollment idempotently.
 */
class EnrollmentSyncService
{
    public function syncStudent(Student $student): void
    {
        $freshStudent = $this->resolveActiveStudent($student);
        if (!$freshStudent) {
            return;
        }

        $term = AcademicTerm::current();
        if (!$term) {
            return;
        }

        $this->syncStudentForTerm($freshStudent, $term);
    }

    public function syncStudentForTerm(Student $student, AcademicTerm $term): void
    {
        $freshStudent = $this->resolveActiveStudent($student);
        if (!$freshStudent) {
            return;
        }

        $offerings = CourseOffering::where('term_id', $term->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        foreach ($offerings as $offeringId) {
            $this->maybeEnroll($freshStudent, $offeringId);
        }
    }

    /**
     * After a schedule rule is added/updated, sync all matching students.
     */
    public function syncOffering(CourseOffering $offering): void
    {
        $freshOffering = CourseOffering::with('term')
            ->where('id', $offering->id)
            ->whereNull('deleted_at')
            ->first();

        if (!$freshOffering || !$freshOffering->term) {
            return;
        }

        $students = Student::where('enrollment_status', 'active')
            ->whereNull('deleted_at')
            ->get();

        foreach ($students as $student) {
            $this->maybeEnroll($student, $freshOffering->id);
        }
    }

    private function resolveActiveStudent(Student $student): ?Student
    {
        return Student::where('id', $student->id)
            ->where('enrollment_status', 'active')
            ->whereNull('deleted_at')
            ->first();
    }

    private function runAtomicTransaction(callable $callback): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }

        $maxAttempts = 8;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                $isSqliteLock = str_contains($msg, 'database is locked')
                    || str_contains($msg, 'The database file is locked')
                    || str_contains($msg, 'database table is locked');

                if (!$isSqliteLock || $attempt === $maxAttempts) {
                    throw $e;
                }

                usleep(15000 * $attempt);
            }
        }

        throw new \RuntimeException('Unreachable transaction retry state.');
    }

    private function maybeEnroll(Student $student, string $offeringId): void
    {
        $this->runAtomicTransaction(function () use ($student, $offeringId) {
            // Re-verify fresh student eligibility & offering existence inside transaction
            $freshStudent = $this->resolveActiveStudent($student);
            if (!$freshStudent) {
                return;
            }

            $offeringExists = CourseOffering::where('id', $offeringId)
                ->whereNull('deleted_at')
                ->exists();
            if (!$offeringExists) {
                return;
            }

            // If any enrollment exists (confirmed or removed), leave it alone
            $exists = OfferingEnrollment::withTrashed()
                ->where('student_id', $freshStudent->id)
                ->where('offering_id', $offeringId)
                ->exists();

            if ($exists) {
                return;
            }

            if (!$this->studentMatchesOffering($freshStudent, $offeringId)) {
                return;
            }

            try {
                OfferingEnrollment::create([
                    'id'          => Str::uuid()->toString(),
                    'student_id'  => $freshStudent->id,
                    'offering_id' => $offeringId,
                    'status'      => 'confirmed',
                    'source'      => 'auto',
                ]);
            } catch (UniqueConstraintViolationException $e) {
                $pairExists = OfferingEnrollment::withTrashed()
                    ->where('student_id', $freshStudent->id)
                    ->where('offering_id', $offeringId)
                    ->exists();

                if (!$pairExists) {
                    throw $e;
                }
            }
        });
    }

    private function studentMatchesOffering(Student $student, string $offeringId): bool
    {
        $rules = ScheduleRule::where('offering_id', $offeringId)
            ->whereNull('deleted_at')
            ->with('departments')
            ->get();

        if ($rules->isEmpty()) {
            return false;
        }

        foreach ($rules as $rule) {
            if ($this->studentMatchesRule($student, $rule)) {
                return true;
            }
        }

        return false;
    }

    private function studentMatchesRule(Student $student, ScheduleRule $rule): bool
    {
        // Year check
        $levels = $rule->academic_levels ?? [];
        if (!empty($levels) && !in_array($student->academic_level, $levels)) {
            return false;
        }

        // Specialization check
        $deptIds = $rule->departments->pluck('id')->toArray();
        if (!empty($deptIds) && !in_array($student->department_id, $deptIds)) {
            return false;
        }

        return true;
    }
}

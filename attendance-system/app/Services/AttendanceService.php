<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AcademicTerm;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClassSession;
use App\Models\Holiday;
use App\Models\Student;
use App\Models\User;
use App\Support\ArabicHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AttendanceService
{
    /**
     * Run a database transaction with bounded backoff retries on SQLite lock contention.
     */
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

    /**
     * Open a session for attendance.
     * Only for a 'scheduled' session of the current term.
     * Populates records_attendance with pending status for all eligible students.
     */
    public function openSession(ClassSession $session, int $lateAfterMinutes = 15): ClassSession
    {
        return $this->runAtomicTransaction(function () use ($session, $lateAfterMinutes) {
            $now = now();

            // Conditional atomic transition as the first statement in the transaction:
            // only transitions when status = 'scheduled', schedule & offering are active in current term,
            // and the session date is not covered by a holiday.
            $affected = ClassSession::where('id', $session->id)
                ->where('status', 'scheduled')
                ->whereHas('schedule.offering.term', fn($q) => $q->where('is_current', 1))
                ->whereNotExists(function ($q) {
                    $q->selectRaw('1')
                        ->from('holidays')
                        ->whereColumn('holidays.from_date', '<=', 'sessions_class.date')
                        ->whereColumn('holidays.to_date', '>=', 'sessions_class.date');
                })
                ->update([
                    'status' => 'open',
                    'opened_at' => $now,
                    'late_after_minutes' => $lateAfterMinutes,
                    'updated_at' => $now,
                ]);

            $fresh = ClassSession::with([
                'schedule' => fn($q) => $q->withTrashed(),
                'schedule.offering.term',
            ])->findOrFail($session->id);

            if ($affected !== 1) {
                $this->ensureOpenableStatus($fresh->status);

                if (!$fresh->schedule || $fresh->schedule->trashed()) {
                    throw new ApiException('تم حذف موعد الجدول المرتبط بهذه الجلسة.', 'SCHEDULE_DELETED', 404);
                }

                if (Holiday::isHoliday($fresh->date)) {
                    throw new ApiException('لا يمكن فتح جلسة في يوم إجازة رسمية.', 'SESSION_ON_HOLIDAY', 422);
                }

                $term = $fresh->schedule?->offering?->term;
                if (!$term || !$term->is_current) {
                    throw new ApiException('لا يمكن فتح جلسة لفصل دراسي غير نشط أو منتهي.', 'TERM_NOT_CURRENT', 422);
                }

                $this->ensureOpenableStatus($fresh->status);
            }

            // Query eligible students from view
            $eligibleStudentIds = DB::table('v_session_eligible_students')
                ->where('session_id', $fresh->id)
                ->pluck('student_id');

            foreach ($eligibleStudentIds as $studentId) {
                $exists = AttendanceRecord::where('session_id', $fresh->id)
                    ->where('student_id', $studentId)
                    ->exists();

                if (!$exists) {
                    AttendanceRecord::create([
                        'id' => Str::uuid()->toString(),
                        'session_id' => $fresh->id,
                        'student_id' => $studentId,
                        'status' => 'pending',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            return $fresh->fresh();
        });
    }

    private function ensureOpenableStatus(?string $status): void
    {
        if ($status === 'open') {
            throw new ApiException(__('app.session_already_open'), 'SESSION_ALREADY_OPEN', 422);
        }

        if ($status === 'closed') {
            throw new ApiException(__('app.session_already_closed'), 'SESSION_ALREADY_CLOSED', 422);
        }

        if ($status === 'cancelled') {
            throw new ApiException('لا يمكن فتح جلسة ملغية.', 'SESSION_CANCELLED', 422);
        }

        if ($status !== 'scheduled') {
            throw new ApiException(__('app.scan_session_not_open'), 'SESSION_NOT_OPEN', 422);
        }
    }

    /**
     * Scan student code for attendance.
     * Checks in strict order with stable error codes:
     * 1. STUDENT_NOT_FOUND
     * 2. STUDENT_INACTIVE
     * 3. SESSION_NOT_OPEN
     * 4. TERM_NOT_CURRENT
     * 5. NOT_ELIGIBLE
     * 6. ALREADY_SCANNED
     * 7. ATTENDANCE_MANUALLY_EXCUSED
     */
    public function scan(ClassSession $session, string $rawCode): array
    {
        $code = ArabicHelper::normalizeUniversityId($rawCode);

        // 1. STUDENT_NOT_FOUND
        $student = Student::with('department')->where('university_id', $code)->first();
        if (!$student) {
            throw new ApiException(__('app.qr_student_not_found'), 'STUDENT_NOT_FOUND', 422);
        }

        // 2. STUDENT_INACTIVE
        if ($student->enrollment_status !== 'active') {
            throw new ApiException(__('app.qr_student_inactive'), 'STUDENT_INACTIVE', 422);
        }

        return $this->runAtomicTransaction(function () use ($session, $student) {
            // Re-read fresh session and term state inside transaction
            $freshSession = ClassSession::with('schedule.offering.term')->find($session->id);

            // 3. SESSION_NOT_OPEN
            if (!$freshSession || $freshSession->status !== 'open') {
                throw new ApiException(__('app.scan_session_not_open'), 'SESSION_NOT_OPEN', 422);
            }

            // 4. TERM_NOT_CURRENT
            $term = $freshSession->schedule?->offering?->term;
            if (!$term || !$term->is_current) {
                throw new ApiException('لا يمكن تسجيل الحضور لجلسة تابعة لفصل دراسي غير حالي.', 'TERM_NOT_CURRENT', 422);
            }

            // 5. NOT_ELIGIBLE
            $isEligible = DB::table('v_session_eligible_students')
                ->where('session_id', $freshSession->id)
                ->where('student_id', $student->id)
                ->exists();

            if (!$isEligible) {
                throw new ApiException(__('app.scan_not_eligible'), 'NOT_ELIGIBLE', 422);
            }

            $record = AttendanceRecord::where('session_id', $freshSession->id)
                ->where('student_id', $student->id)
                ->first();

            if (!$record) {
                $record = AttendanceRecord::create([
                    'id' => Str::uuid()->toString(),
                    'session_id' => $freshSession->id,
                    'student_id' => $student->id,
                    'status' => 'pending',
                ]);
            }

            // 6. ALREADY_SCANNED
            if (in_array($record->status, ['present', 'late'], true)) {
                throw new ApiException(__('app.scan_already_scanned'), 'ALREADY_SCANNED', 422);
            }

            // 7. ATTENDANCE_MANUALLY_EXCUSED
            if ($record->status === 'absent' && $record->excuse_note !== null) {
                throw new ApiException(__('app.scan_manually_excused'), 'ATTENDANCE_MANUALLY_EXCUSED', 422);
            }

            $now = now();
            $openedAt = $freshSession->opened_at ? Carbon::parse($freshSession->opened_at) : $now;
            $lateThreshold = $openedAt->copy()->addMinutes($freshSession->late_after_minutes ?? 15);

            $status = $now->lte($lateThreshold) ? 'present' : 'late';

            $record->update([
                'status' => $status,
                'scanned_at' => $now,
                'method' => 'qr',
            ]);

            // Live counters
            $counts = AttendanceRecord::where('session_id', $freshSession->id)
                ->selectRaw("
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_count,
                    SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as late_count,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                    SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as absent_count
                ")->first();

            return [
                'student' => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'university_id' => $student->university_id,
                    'academic_level' => $student->academic_level,
                    'specialization' => $student->department?->name,
                ],
                'status' => $status,
                'scanned_at' => $now->toDateTimeString(),
                'counters' => [
                    'present' => (int)$counts->present_count,
                    'late' => (int)$counts->late_count,
                    'pending' => (int)$counts->pending_count,
                    'absent' => (int)$counts->absent_count,
                    'total' => (int)$counts->total,
                ],
            ];
        });
    }

    /**
     * Close a session: every 'pending' -> 'absent', status 'closed', with audit logging.
     */
    public function closeSession(ClassSession $session, ?User $actor = null): ClassSession
    {
        return $this->runAtomicTransaction(function () use ($session, $actor) {
            $now = now();

            // Conditional atomic transition as the first statement in the transaction
            $affected = ClassSession::where('id', $session->id)
                ->where('status', 'open')
                ->update([
                    'status' => 'closed',
                    'closed_at' => $now,
                    'updated_at' => $now,
                ]);

            $fresh = ClassSession::findOrFail($session->id);

            if ($affected !== 1) {
                $this->ensureClosableStatus($fresh->status);
            }

            // Set all remaining pending records to absent
            $absentCount = AttendanceRecord::where('session_id', $fresh->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'absent',
                    'updated_at' => $now,
                ]);

            $resolvedActor = $actor ?? User::first();
            AuditLog::create([
                'id' => Str::uuid()->toString(),
                'user_id' => $resolvedActor?->id ?? User::firstOrFail()->id,
                'action' => 'close_session',
                'entity_type' => 'ClassSession',
                'entity_id' => $fresh->id,
                'old_value' => [
                    'status' => 'open',
                    'opened_at' => $fresh->opened_at?->toDateTimeString(),
                ],
                'new_value' => [
                    'status' => 'closed',
                    'closed_at' => $now->toDateTimeString(),
                    'marked_absent_count' => $absentCount,
                ],
            ]);

            return $fresh->fresh();
        });
    }

    private function ensureClosableStatus(?string $status): void
    {
        if ($status === 'closed') {
            throw new ApiException(__('app.session_already_closed'), 'SESSION_ALREADY_CLOSED', 422);
        }

        if ($status !== 'open') {
            throw new ApiException(__('app.scan_session_not_open'), 'SESSION_NOT_OPEN', 422);
        }
    }

    /**
     * Update an attendance record manually with audit logging.
     */
    public function updateRecord(AttendanceRecord $record, array $data, ?User $actor = null): AttendanceRecord
    {
        $status = $data['status'] ?? $record->status;
        $rawNote = $data['excuse_note'] ?? null;
        $excuseNote = is_string($rawNote) && trim($rawNote) !== '' ? trim($rawNote) : null;

        if ($excuseNote !== null && $status !== 'absent') {
            throw new ApiException(__('app.excuse_note_requires_absent'), 'EXCUSE_REQUIRES_ABSENT', 422);
        }

        $actor = $actor ?? User::first();

        return DB::transaction(function () use ($record, $status, $excuseNote, $actor) {
            $old = [
                'status' => $record->status,
                'excuse_note' => $record->excuse_note,
                'method' => $record->method,
            ];

            $record->update([
                'status' => $status,
                'excuse_note' => $excuseNote,
                'method' => 'manual',
                'modified_by' => $actor?->id,
            ]);

            $new = [
                'status' => $record->status,
                'excuse_note' => $record->excuse_note,
                'method' => $record->method,
            ];

            AuditLog::create([
                'id' => Str::uuid()->toString(),
                'user_id' => $actor?->id ?? User::firstOrFail()->id,
                'action' => 'update_attendance_record',
                'entity_type' => 'AttendanceRecord',
                'entity_id' => $record->id,
                'old_value' => $old,
                'new_value' => $new,
            ]);

            return $record->fresh();
        });
    }

    /**
     * Cancel a scheduled session atomically with audit logging.
     */
    public function cancelSession(ClassSession $session, ?string $reason = null, ?User $actor = null): ClassSession
    {
        return $this->runAtomicTransaction(function () use ($session, $reason, $actor) {
            $now = now();

            // Conditional atomic transition as the first statement in the transaction
            $affected = ClassSession::where('id', $session->id)
                ->where('status', 'scheduled')
                ->update([
                    'status' => 'cancelled',
                    'updated_at' => $now,
                ]);

            $fresh = ClassSession::findOrFail($session->id);

            if ($affected !== 1) {
                throw new ApiException('لا يمكن إلغاء جلسة غير مجدولة.', 'CANNOT_CANCEL_SESSION', 422);
            }

            $resolvedActor = $actor ?? User::first();
            AuditLog::create([
                'id' => Str::uuid()->toString(),
                'user_id' => $resolvedActor?->id ?? User::firstOrFail()->id,
                'action' => 'cancel_session',
                'entity_type' => 'ClassSession',
                'entity_id' => $fresh->id,
                'old_value' => ['status' => 'scheduled'],
                'new_value' => ['status' => 'cancelled', 'reason' => $reason],
            ]);

            return $fresh->fresh();
        });
    }
}

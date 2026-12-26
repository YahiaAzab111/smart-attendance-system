<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\AcademicTerm;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * حذف إجازة بعد ما لغت جلسة مجدولة لازم يرجّع الجلسة scheduled،
 * من غير ما يلمس جلسة مفتوحة/مقفولة أو ملغية يدوياً.
 */
class HolidaySessionRestoreTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;
    protected User $owner;
    protected ScheduleRule $rule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = EnsureDeviceToken::resolveToken();

        $this->owner = User::create(['id' => 'u-hol-1', 'name' => 'دكتور اختبار', 'role' => 'doctor']);
        $term = AcademicTerm::create([
            'id' => 'term-hol', 'year' => 2026, 'term_name' => 'ربيع 2026',
            'start_date' => '2026-02-01', 'end_date' => '2026-06-30', 'is_current' => 1,
        ]);
        $dept = Department::create(['id' => 'd-hol', 'name' => 'حاسبات']);
        $room = Room::create(['id' => 'r-hol', 'name' => 'قاعة أ']);
        $course = Course::create(['id' => 'c-hol', 'code' => 'CSHOL', 'name' => 'مادة اختبار']);
        $offering = CourseOffering::create(['id' => 'off-hol', 'course_id' => $course->id, 'term_id' => $term->id]);
        $this->rule = ScheduleRule::create([
            'id' => 'rule-hol', 'offering_id' => $offering->id, 'room_id' => $room->id,
            'type' => 'lecture', 'instructor_id' => $this->owner->id, 'weekday' => 'sun',
            'start_time' => '10:00', 'end_time' => '12:00', 'academic_levels' => [1],
        ]);
    }

    private function makeSession(string $id, string $date, string $status, array $extra = []): ClassSession
    {
        return ClassSession::create(array_merge([
            'id' => $id, 'schedule_id' => $this->rule->id, 'date' => $date, 'status' => $status,
        ], $extra));
    }

    private function createHoliday(string $from, string $to): string
    {
        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/holidays', ['from_date' => $from, 'to_date' => $to, 'reason' => 'إجازة اختبار']);
        $res->assertStatus(201);
        return $res->json('data.id');
    }

    private function deleteHoliday(string $id): void
    {
        $this->withHeader('X-Device-Token', $this->token)
            ->deleteJson("/api/holidays/{$id}")
            ->assertStatus(200);
    }

    public function test_deleting_holiday_restores_scheduled_session_it_cancelled(): void
    {
        $session = $this->makeSession('sess-hol-1', '2026-02-08', 'scheduled');

        $holidayId = $this->createHoliday('2026-02-07', '2026-02-09');
        $this->assertSame('cancelled', $session->fresh()->status);

        $this->deleteHoliday($holidayId);
        $this->assertSame('scheduled', $session->fresh()->status);

        // Audit: الإلغاء بسبب الإجازة والاسترجاع بعد حذفها متسجلين
        $this->assertDatabaseHas('logs_audit', [
            'action' => 'cancel_session_by_holiday', 'entity_id' => $session->id,
        ]);
        $this->assertDatabaseHas('logs_audit', [
            'action' => 'restore_session_after_holiday', 'entity_id' => $session->id,
        ]);
    }

    public function test_open_and_closed_sessions_are_unaffected_by_holiday_create_and_delete(): void
    {
        $open = $this->makeSession('sess-hol-open', '2026-02-08', 'open', ['opened_at' => now()]);
        $closed = $this->makeSession('sess-hol-closed', '2026-02-09', 'closed', [
            'opened_at' => now()->subHours(2), 'closed_at' => now()->subHour(),
        ]);

        $holidayId = $this->createHoliday('2026-02-07', '2026-02-10');
        $this->assertSame('open', $open->fresh()->status);
        $this->assertSame('closed', $closed->fresh()->status);

        $this->deleteHoliday($holidayId);
        $this->assertSame('open', $open->fresh()->status);
        $this->assertSame('closed', $closed->fresh()->status);
    }

    public function test_manually_cancelled_session_is_not_restored_by_holiday_delete(): void
    {
        $session = $this->makeSession('sess-hol-manual', '2026-02-08', 'scheduled');

        // إلغاء يدوي (بيكتب audit cancel_session) قبل الإجازة
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/cancel", ['reason' => 'ظرف طارئ'])
            ->assertStatus(200);
        $this->assertSame('cancelled', $session->fresh()->status);

        $holidayId = $this->createHoliday('2026-02-07', '2026-02-09');
        $this->deleteHoliday($holidayId);

        $this->assertSame('cancelled', $session->fresh()->status);
    }

    public function test_session_stays_cancelled_until_last_overlapping_holiday_is_deleted(): void
    {
        $session = $this->makeSession('sess-hol-overlap', '2026-02-08', 'scheduled');

        $first = $this->createHoliday('2026-02-07', '2026-02-09');
        $second = $this->createHoliday('2026-02-08', '2026-02-10');
        $this->assertSame('cancelled', $session->fresh()->status);

        $this->deleteHoliday($first);
        $this->assertSame('cancelled', $session->fresh()->status, 'لسه في إجازة تانية مغطية اليوم');

        $this->deleteHoliday($second);
        $this->assertSame('scheduled', $session->fresh()->status);
    }

    public function test_api_messages_and_validation_errors_are_arabic(): void
    {
        $this->assertSame('ar', app()->getLocale());

        // رسالة validation حقيقية من طلب API: from_date ناقص وصيغة غلط
        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/holidays', ['to_date' => 'not-a-date']);
        $res->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');

        $fromErrors = $res->json('errors.from_date');
        $this->assertNotEmpty($fromErrors);
        $this->assertStringContainsString('تاريخ البداية', $fromErrors[0]);
        $this->assertStringContainsString('مطلوب', $fromErrors[0]);

        $toErrors = $res->json('errors.to_date');
        $this->assertNotEmpty($toErrors);
        $this->assertStringContainsString('تاريخ النهاية', $toErrors[0]);

        // رسالة نجاح عربي مش مفتاح ترجمة خام
        $ok = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/holidays', ['from_date' => '2026-03-01', 'to_date' => '2026-03-01']);
        $ok->assertStatus(201);
        $this->assertSame('تم إضافة الإجازة بنجاح.', $ok->json('message'));
    }
}

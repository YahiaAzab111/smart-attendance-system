<?php

namespace Database\Seeders;

use App\Models\AcademicTerm;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\OfferingEnrollment;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DemoSeeder extends Seeder
{
    /**
     * Run demo database seeds (dev/local only).
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command->error('لا يمكن تشغيل البيانات التجريبية في بيئة الإنتاج!');
            return;
        }

        // 1. Owner
        $owner = User::firstOrCreate([], [
            'id' => Str::uuid()->toString(),
            'name' => 'أ.د. عصام علي',
            'role' => 'doctor',
        ]);

        // 2. Term
        $term = AcademicTerm::create([
            'id' => Str::uuid()->toString(),
            'year' => 2026,
            'term_name' => 'خريف 2026',
            'start_date' => Carbon::now()->subWeeks(4)->toDateString(),
            'end_date' => Carbon::now()->addWeeks(12)->toDateString(),
            'is_current' => 1,
        ]);

        // 3. Departments
        $cs = Department::create(['id' => Str::uuid()->toString(), 'name' => 'علوم الحاسب']);
        $is = Department::create(['id' => Str::uuid()->toString(), 'name' => 'نظم المعلومات']);

        // 4. Rooms
        $hallA = Room::create(['id' => Str::uuid()->toString(), 'name' => 'مدرج أ', 'capacity' => 150]);
        $lab1 = Room::create(['id' => Str::uuid()->toString(), 'name' => 'معمل حاسب 1', 'capacity' => 30]);

        // 5. Courses & Offerings
        $c1 = Course::create(['id' => Str::uuid()->toString(), 'code' => 'CS301', 'name' => 'ذكاء اصطناعي']);
        $offering1 = CourseOffering::create([
            'id' => Str::uuid()->toString(),
            'course_id' => $c1->id,
            'term_id' => $term->id,
        ]);

        // 6. Schedule Rules
        $rule1 = ScheduleRule::create([
            'id' => Str::uuid()->toString(),
            'offering_id' => $offering1->id,
            'type' => 'lecture',
            'instructor_id' => $owner->id,
            'room_id' => $hallA->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [3],
        ]);
        $rule1->departments()->attach([$cs->id, $is->id]);

        // 7. Students
        $studentsData = [
            ['20240001', 'أحمد محمود السيد', 3, $cs->id],
            ['20240002', 'سارة إبراهيم حسن', 3, $cs->id],
            ['20240003', 'عمر طارق النجار', 3, $is->id],
            ['20240004', 'مريم خالد عبد الله', 3, $is->id],
            ['20240005', 'يوسف مصطفى كمال', 3, $cs->id],
        ];

        foreach ($studentsData as $st) {
            $s = Student::create([
                'id' => Str::uuid()->toString(),
                'university_id' => $st[0],
                'name' => $st[1],
                'academic_level' => $st[2],
                'department_id' => $st[3],
                'enrollment_status' => 'active',
            ]);

            OfferingEnrollment::create([
                'id' => Str::uuid()->toString(),
                'offering_id' => $offering1->id,
                'student_id' => $s->id,
                'status' => 'confirmed',
                'source' => 'auto',
            ]);
        }
    }
}

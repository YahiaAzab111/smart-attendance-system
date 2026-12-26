<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\Department;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class StudentSearchOptimizationTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;
    protected Department $csDept;
    protected Department $isDept;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = EnsureDeviceToken::resolveToken();
        $this->csDept = Department::create(['id' => 'd-att10-cs', 'name' => 'علوم حاسب']);
        $this->isDept = Department::create(['id' => 'd-att10-is', 'name' => 'نظم معلومات']);
    }

    private function authHeaders(): array
    {
        return ['X-Device-Token' => $this->token];
    }

    public function test_a_unfiltered_full_list_preserves_complete_alphabetical_results(): void
    {
        Student::create([
            'id' => 'st-a-2',
            'university_id' => '20260002',
            'name' => 'باسم خالد',
            'email' => 'bassem@example.test',
            'department_id' => $this->csDept->id,
            'academic_level' => 2,
            'enrollment_status' => 'active',
        ]);
        Student::create([
            'id' => 'st-a-1',
            'university_id' => '20260001',
            'name' => 'أحمد علي',
            'email' => null,
            'department_id' => $this->isDept->id,
            'academic_level' => 1,
            'enrollment_status' => 'suspended',
        ]);

        $response = $this->withHeaders($this->authHeaders())
            ->getJson('/api/students');

        $response->assertOk()
            ->assertExactJsonStructure(['data'])
            ->assertJsonCount(2, 'data');

        $data = $response->json('data');
        $this->assertSame(['أحمد علي', 'باسم خالد'], array_column($data, 'name'));
    }

    public function test_b_arabic_name_search_normalization_matches_previous_semantics(): void
    {
        Student::create([
            'id' => 'st-b-1',
            'university_id' => '20260101',
            'name' => 'مُحَمَّد عَلِىّ هِجْرَة',
            'department_id' => $this->csDept->id,
            'academic_level' => 3,
            'enrollment_status' => 'active',
        ]);
        Student::create([
            'id' => 'st-b-2',
            'university_id' => '20260102',
            'name' => 'سارة محمود',
            'department_id' => $this->isDept->id,
            'academic_level' => 3,
            'enrollment_status' => 'active',
        ]);

        $response = $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('محمد علي هجره'));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'st-b-1');
    }

    public function test_c_university_id_search_supports_arabic_indic_persian_and_english_digits(): void
    {
        Student::create([
            'id' => 'st-c-1',
            'university_id' => '20269012',
            'name' => 'كريم طارق',
            'department_id' => $this->csDept->id,
            'academic_level' => 4,
            'enrollment_status' => 'active',
        ]);
        Student::create([
            'id' => 'st-c-2',
            'university_id' => 'CS2026Z9',
            'name' => 'مريم سامي',
            'department_id' => $this->isDept->id,
            'academic_level' => 4,
            'enrollment_status' => 'active',
        ]);

        // Arabic-Indic digits
        $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('٢٠٢٦٩٠١٢'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'st-c-1');

        // Persian digits
        $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('۲۰۲۶۹۰۱۲'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'st-c-1');

        // Lowercase English + spaces around/inside code
        $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode(' cs 2026 z9 '))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'st-c-2');
    }

    public function test_d_alef_and_ya_variants_normalize_consistently(): void
    {
        Student::create([
            'id' => 'st-d-1',
            'university_id' => '20260201',
            'name' => 'إبراهيم يحيى',
            'department_id' => $this->csDept->id,
            'academic_level' => 2,
            'enrollment_status' => 'active',
        ]);
        Student::create([
            'id' => 'st-d-2',
            'university_id' => '20260202',
            'name' => 'آمنة مصطفى',
            'department_id' => $this->csDept->id,
            'academic_level' => 2,
            'enrollment_status' => 'active',
        ]);

        $res1 = $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('ابراهيم يحيي'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame('st-d-1', $res1->json('data.0.id'));

        $res2 = $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('امنة مصطفي'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame('st-d-2', $res2->json('data.0.id'));
    }

    public function test_e_department_relations_are_eager_loaded_including_nullable_department(): void
    {
        Student::create([
            'id' => 'st-e-1',
            'university_id' => '20260301',
            'name' => 'طارق نبيل',
            'department_id' => $this->csDept->id,
            'academic_level' => 1,
            'enrollment_status' => 'active',
        ]);
        Student::create([
            'id' => 'st-e-2',
            'university_id' => '20260302',
            'name' => 'طارق عامر',
            'department_id' => null,
            'academic_level' => 1,
            'enrollment_status' => 'active',
        ]);

        $res = $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('طارق'))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $rows = collect($res->json('data'))->keyBy('id');
        $this->assertSame($this->csDept->id, $rows['st-e-1']['department']['id']);
        $this->assertSame('علوم حاسب', $rows['st-e-1']['department']['name']);
        $this->assertNull($rows['st-e-2']['department_id']);
        $this->assertNull($rows['st-e-2']['department']);
    }

    public function test_f_soft_deleted_students_remain_excluded_from_search_and_list(): void
    {
        $active = Student::create([
            'id' => 'st-f-1',
            'university_id' => '20260401',
            'name' => 'نور الهدى نشط',
            'department_id' => $this->csDept->id,
            'academic_level' => 2,
            'enrollment_status' => 'active',
        ]);
        $deleted = Student::create([
            'id' => 'st-f-2',
            'university_id' => '20260402',
            'name' => 'نور الهدى محذوف',
            'department_id' => $this->csDept->id,
            'academic_level' => 2,
            'enrollment_status' => 'active',
        ]);
        $deleted->delete();

        $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('نور الهدى'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id);

        $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('20260402'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_g_empty_and_whitespace_q_behave_like_unfiltered_list(): void
    {
        Student::create([
            'id' => 'st-g-1',
            'university_id' => '20260501',
            'name' => 'زياد شريف',
            'department_id' => $this->csDept->id,
            'academic_level' => 1,
            'enrollment_status' => 'active',
        ]);
        Student::create([
            'id' => 'st-g-2',
            'university_id' => '20260502',
            'name' => 'هدى جمال',
            'department_id' => $this->isDept->id,
            'academic_level' => 2,
            'enrollment_status' => 'active',
        ]);

        $baseline = $this->withHeaders($this->authHeaders())->getJson('/api/students')->assertOk()->json('data');
        $emptyQ = $this->withHeaders($this->authHeaders())->getJson('/api/students?q=')->assertOk()->json('data');
        $spacesQ = $this->withHeaders($this->authHeaders())->getJson('/api/students?q=' . urlencode('   '))->assertOk()->json('data');

        $this->assertCount(2, $baseline);
        $this->assertSame($baseline, $emptyQ);
        $this->assertSame($baseline, $spacesQ);
    }

    public function test_h_response_includes_every_field_expected_by_frontend_contract(): void
    {
        $student = Student::create([
            'id' => 'st-h-1',
            'university_id' => '20260601',
            'name' => 'سلمى عادل',
            'email' => 'salma@example.test',
            'department_id' => $this->csDept->id,
            'academic_level' => 4,
            'enrollment_status' => 'active',
        ]);

        foreach (['/api/students', '/api/students?q=' . urlencode('سلمى')] as $uri) {
            $res = $this->withHeaders($this->authHeaders())->getJson($uri)->assertOk();
            $row = $res->json('data.0');

            $this->assertSame($student->id, $row['id']);
            $this->assertSame('20260601', $row['university_id']);
            $this->assertSame('سلمى عادل', $row['name']);
            $this->assertSame('salma@example.test', $row['email']);
            $this->assertSame($this->csDept->id, $row['department_id']);
            $this->assertIsInt($row['academic_level']);
            $this->assertSame(4, $row['academic_level']);
            $this->assertSame('active', $row['enrollment_status']);
            $this->assertIsArray($row['department']);
            $this->assertSame('علوم حاسب', $row['department']['name']);
        }
    }

    public function test_i_large_dataset_filters_in_sql_before_hydrating_student_models(): void
    {
        $thirdDept = Department::create(['id' => 'd-att10-ai', 'name' => 'ذكاء اصطناعي']);
        $depts = [$this->csDept->id, $this->isDept->id, $thirdDept->id];
        $now = now()->toDateTimeString();

        $batch = [];
        for ($i = 1; $i <= 5050; $i++) {
            $isDeleted = $i > 5000;
            $name = match ($i) {
                2500 => 'إبراهيم عَلِى مصطفى',
                2501 => 'أحمد يحيى مصطفى',
                5001 => 'إبراهيم محذوف',
                default => "طالب تجريبي رقم {$i}",
            };
            $uid = match ($i) {
                2500 => 'CS2026Z99',
                2501 => '20267788',
                5001 => 'CS2026DEL',
                default => sprintf('2026%06d', $i),
            };

            $batch[] = [
                'id' => sprintf('st-5k-%05d', $i),
                'university_id' => $uid,
                'name' => $name,
                'email' => "s{$i}@example.test",
                'department_id' => $depts[$i % 3],
                'academic_level' => ($i % 4) + 1,
                'enrollment_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => $isDeleted ? $now : null,
            ];

            if (count($batch) === 500) {
                DB::table('students')->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            DB::table('students')->insert($batch);
        }

        $hydratedModels = 0;
        Event::listen('eloquent.retrieved: ' . Student::class, function () use (&$hydratedModels) {
            $hydratedModels++;
        });

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('ابراهيم علي'));

        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        Event::forget('eloquent.retrieved: ' . Student::class);

        $res->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame('st-5k-02500', $res->json('data.0.id'));
        $this->assertSame(1, $hydratedModels, 'Expected SQL filtering to hydrate only matching Student models.');
        $this->assertLessThanOrEqual(2, count($queries));
        $this->assertStringContainsString('norm_ar_search', $queries[0]['query']);
        $this->assertStringContainsString('norm_univ_id', $queries[0]['query']);

        // Also confirm Persian digits & English university ID lookup on the 5,000+ dataset
        $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('۲۰۲۶۷۷۸۸'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'st-5k-02501');

        $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('cs2026z99'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'st-5k-02500');
    }

    public function test_j_no_server_side_pagination_or_result_truncation_is_introduced(): void
    {
        $now = now()->toDateTimeString();
        $rows = [];
        for ($i = 1; $i <= 120; $i++) {
            $rows[] = [
                'id' => sprintf('st-j-%03d', $i),
                'university_id' => sprintf('202688%03d', $i),
                'name' => sprintf('طالب مكرر %03d', $i),
                'email' => null,
                'department_id' => $this->csDept->id,
                'academic_level' => 1,
                'enrollment_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ];
        }
        DB::table('students')->insert($rows);

        $allRes = $this->withHeaders($this->authHeaders())->getJson('/api/students')->assertOk();
        $allRes->assertJsonCount(120, 'data')
            ->assertJsonMissingPath('current_page')
            ->assertJsonMissingPath('last_page')
            ->assertJsonMissingPath('per_page')
            ->assertJsonMissingPath('total')
            ->assertJsonMissingPath('links');

        $searchRes = $this->withHeaders($this->authHeaders())
            ->getJson('/api/students?q=' . urlencode('طالب مكرر'))
            ->assertOk();
        $searchRes->assertJsonCount(120, 'data')
            ->assertJsonMissingPath('current_page')
            ->assertJsonMissingPath('total');
    }
}

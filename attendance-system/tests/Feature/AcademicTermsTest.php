<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\AcademicTerm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcademicTermsTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = EnsureDeviceToken::resolveToken();
    }

    public function test_first_created_term_automatically_becomes_current(): void
    {
        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/terms', [
                'year' => 2026,
                'term_name' => 'الفصل الأول',
                'start_date' => '2026-09-20',
                'end_date' => '2027-01-20',
            ]);

        $res->assertStatus(201);
        $term1Id = $res->json('data.id');

        $this->assertTrue((bool)AcademicTerm::find($term1Id)->is_current);
    }

    public function test_make_current_switches_current_flag(): void
    {
        $t1 = AcademicTerm::create([
            'id' => 'term-1',
            'year' => 2025,
            'term_name' => 'الفصل الأول',
            'start_date' => '2025-09-01',
            'end_date' => '2026-01-15',
            'is_current' => 1,
        ]);

        $t2 = AcademicTerm::create([
            'id' => 'term-2',
            'year' => 2026,
            'term_name' => 'الفصل الثاني',
            'start_date' => '2026-02-01',
            'end_date' => '2026-06-15',
            'is_current' => 0,
        ]);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/terms/{$t2->id}/make-current");

        $res->assertStatus(200);

        $this->assertFalse((bool)$t1->fresh()->is_current);
        $this->assertTrue((bool)$t2->fresh()->is_current);
    }

    public function test_duplicate_term_and_partial_invalid_date_patch_return_422(): void
    {
        $t1 = AcademicTerm::create([
            'id' => 'term-dup-1',
            'year' => 2026,
            'term_name' => 'الفصل الأول',
            'start_date' => '2026-09-20',
            'end_date' => '2027-01-20',
            'is_current' => 1,
        ]);

        // Duplicate (year, term_name) -> 422, not 500
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/terms', [
                'year' => 2026,
                'term_name' => 'الفصل الأول',
                'start_date' => '2026-09-25',
                'end_date' => '2027-01-25',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        // Partial PATCH with start_date >= existing end_date -> 422, not 500
        $this->withHeader('X-Device-Token', $this->token)
            ->patchJson("/api/terms/{$t1->id}", [
                'start_date' => '2027-02-01',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');
    }
}

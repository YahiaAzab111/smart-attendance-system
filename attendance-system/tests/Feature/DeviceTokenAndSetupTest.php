<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceTokenAndSetupTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = EnsureDeviceToken::resolveToken();
    }

    public function test_health_check_does_not_require_token(): void
    {
        $response = $this->getJson('/api/health');
        $response->assertStatus(200)
            ->assertJson(['status' => 'ok']);
    }

    public function test_routes_require_device_token(): void
    {
        $response = $this->getJson('/api/setup/status');
        $response->assertStatus(401)
            ->assertJson([
                'code' => 'DEVICE_TOKEN_INVALID',
            ]);
    }

    public function test_valid_token_allows_access(): void
    {
        $response = $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/setup/status');
        $response->assertStatus(200)
            ->assertJson(['is_setup' => false]);
    }

    public function test_setup_creates_owner_once_only(): void
    {
        $response = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/setup', [
                'name' => 'د. محمد مصطفى',
                'role' => 'doctor',
            ]);

        $response->assertStatus(201)
            ->assertJson([
                'user' => [
                    'name' => 'د. محمد مصطفى',
                    'role' => 'doctor',
                ],
            ]);

        $this->assertDatabaseHas('users', [
            'name' => 'د. محمد مصطفى',
            'role' => 'doctor',
        ]);

        // Second setup attempt must fail (409)
        $second = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/setup', [
                'name' => 'د. آخر',
                'role' => 'doctor',
            ]);

        $second->assertStatus(409)
            ->assertJson(['code' => 'ALREADY_SETUP']);
    }

    public function test_get_and_patch_owner_profile(): void
    {
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/setup', [
                'name' => 'م. حسام',
                'role' => 'teaching_assistant',
            ]);

        $getRes = $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/me');
        $getRes->assertStatus(200)
            ->assertJsonPath('user.name', 'م. حسام');

        $patchRes = $this->withHeader('X-Device-Token', $this->token)
            ->patchJson('/api/me', [
                'name' => 'د. حسام الدين',
                'role' => 'doctor',
            ]);

        $patchRes->assertStatus(200)
            ->assertJsonPath('user.name', 'د. حسام الدين')
            ->assertJsonPath('user.role', 'doctor');
    }
}

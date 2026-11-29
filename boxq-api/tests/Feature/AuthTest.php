<?php

namespace Tests\Feature;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        User::query()->delete();
        PersonalAccessToken::query()->delete();
    }

    protected function tearDown(): void
    {
        User::query()->delete();
        PersonalAccessToken::query()->delete();

        parent::tearDown();
    }

    public function test_registration_returns_403_when_public_registration_is_disabled(): void
    {
        config(['boxq.registration.allow_public' => false]);

        $response = $this->postJson('/api/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'department' => 'Engineering',
            'password' => 'password123',
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'message' => 'Public registration is disabled. Please contact your administrator.',
            ]);
    }

    public function test_user_can_register_login_and_access_protected_user_endpoint(): void
    {
        config(['boxq.registration.allow_public' => true]);

        $registerResponse = $this->postJson('/api/register', [
            'name' => 'Adeline',
            'email' => 'Adeline@Example.com',
            'department' => 'Engineering',
            'password' => 'password123',
        ]);

        $registerResponse->assertStatus(201)
            ->assertJsonPath('user.email', 'adeline@example.com')
            ->assertJsonPath('user.role', User::ROLE_EMPLOYEE);

        $token = $registerResponse->json('token');
        $this->assertNotEmpty($token);
        [$tokenId, $plain] = explode('|', $token, 2);
        $this->assertNotEmpty($tokenId);
        $this->assertNotEmpty($plain);

        $meResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/user');

        $meResponse->assertStatus(200)
            ->assertJson([
                'email' => 'adeline@example.com',
                'name' => 'Adeline',
                'department' => 'Engineering',
            ]);
        $this->assertArrayNotHasKey('data', $meResponse->json());

        $logoutResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/logout');

        $logoutResponse->assertStatus(200);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_deactivated_user_cannot_login(): void
    {
        User::create([
            'name' => 'Inactive User',
            'email' => 'inactive@example.com',
            'password' => 'password123',
            'department' => 'Finance',
            'role' => User::ROLE_EMPLOYEE,
            'is_active' => false,
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'inactive@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(403)
            ->assertJson(['message' => 'This account has been deactivated.']);
    }

    public function test_mongodb_connection_is_configured_for_testing(): void
    {
        $this->assertSame('mongodb', DB::getDefaultConnection());
    }
}

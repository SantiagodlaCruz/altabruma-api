<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\GoogleIdTokenVerifier;
use Database\Seeders\PermissionAndRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionAndRoleSeeder::class);
    }

    private function fakeVerifierReturning(array $payload): void
    {
        $this->mock(GoogleIdTokenVerifier::class, function ($mock) use ($payload) {
            $mock->shouldReceive('verify')->once()->with('fake-credential')->andReturn($payload);
        });
    }

    public function test_new_user_is_created_and_logged_in_with_google(): void
    {
        $this->fakeVerifierReturning([
            'sub' => 'google-sub-123',
            'email' => 'nueva@cliente.com',
            'email_verified' => true,
            'name' => 'Nueva Clienta',
            'picture' => 'https://lh3.googleusercontent.com/avatar.jpg',
        ]);

        $response = $this->postJson('/api/v1/auth/google', ['credential' => 'fake-credential']);

        $response->assertStatus(201)
            ->assertJsonPath('is_new_user', true)
            ->assertJsonPath('user.email', 'nueva@cliente.com')
            ->assertJsonPath('user.avatar_url', 'https://lh3.googleusercontent.com/avatar.jpg')
            ->assertJsonStructure(['message', 'user', 'token', 'is_new_user']);

        $user = User::where('email', 'nueva@cliente.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('google-sub-123', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('customer'));
    }

    public function test_existing_user_by_email_is_linked_without_duplicating(): void
    {
        $existing = User::factory()->create([
            'email' => 'cliente@existente.com',
            'google_id' => null,
        ]);
        $existing->assignRole('customer');

        $this->fakeVerifierReturning([
            'sub' => 'google-sub-456',
            'email' => 'cliente@existente.com',
            'email_verified' => true,
            'name' => 'Cliente Existente',
            'picture' => null,
        ]);

        $response = $this->postJson('/api/v1/auth/google', ['credential' => 'fake-credential']);

        $response->assertStatus(200)->assertJsonPath('is_new_user', false);

        $this->assertSame(1, User::where('email', 'cliente@existente.com')->count());
        $existing->refresh();
        $this->assertSame('google-sub-456', $existing->google_id);
    }

    public function test_user_already_linked_by_google_id_logs_in_without_duplicating(): void
    {
        $linked = User::factory()->create([
            'email' => 'ya@vinculado.com',
            'google_id' => 'google-sub-789',
        ]);
        $linked->assignRole('customer');

        $this->fakeVerifierReturning([
            'sub' => 'google-sub-789',
            'email' => 'ya@vinculado.com',
            'email_verified' => true,
            'name' => 'Ya Vinculado',
            'picture' => null,
        ]);

        $response = $this->postJson('/api/v1/auth/google', ['credential' => 'fake-credential']);

        $response->assertStatus(200)->assertJsonPath('is_new_user', false);
        $this->assertSame(1, User::where('google_id', 'google-sub-789')->count());
    }

    public function test_inactive_account_cannot_login_with_google(): void
    {
        $inactive = User::factory()->create([
            'email' => 'inactivo@cliente.com',
            'google_id' => 'google-sub-000',
            'is_active' => false,
        ]);
        $inactive->assignRole('customer');

        $this->fakeVerifierReturning([
            'sub' => 'google-sub-000',
            'email' => 'inactivo@cliente.com',
            'email_verified' => true,
            'name' => 'Inactivo',
            'picture' => null,
        ]);

        $response = $this->postJson('/api/v1/auth/google', ['credential' => 'fake-credential']);

        $response->assertStatus(403)->assertJsonPath('error', 'account_inactive');
    }

    public function test_invalid_or_expired_credential_is_rejected_without_creating_user(): void
    {
        $baselineUserCount = User::count();

        $this->mock(GoogleIdTokenVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->with('credencial-invalida')->andThrow(
                ValidationException::withMessages(['credential' => ['El token de Google proporcionado no es válido o expiró.']])
            );
        });

        $response = $this->postJson('/api/v1/auth/google', ['credential' => 'credencial-invalida']);

        $response->assertStatus(422);
        $this->assertSame($baselineUserCount, User::count());
    }

    public function test_login_with_valid_google_access_token_creates_user(): void
    {
        $this->mock(GoogleIdTokenVerifier::class, function ($mock) {
            $mock->shouldReceive('verifyAccessToken')->once()->with('fake-access-token')->andReturn([
                'sub' => 'google-oauth-sub-123',
                'email' => 'oauth@cliente.com',
                'email_verified' => true,
                'name' => 'OAuth Cliente',
                'picture' => 'https://lh3.googleusercontent.com/oauth.jpg',
            ]);
        });

        $response = $this->postJson('/api/v1/auth/google', ['access_token' => 'fake-access-token']);

        $response->assertStatus(201)
            ->assertJsonPath('is_new_user', true)
            ->assertJsonPath('user.email', 'oauth@cliente.com')
            ->assertJsonStructure(['message', 'user', 'token', 'is_new_user']);

        $this->assertDatabaseHas('users', [
            'email' => 'oauth@cliente.com',
            'google_id' => 'google-oauth-sub-123',
        ]);
    }

    public function test_invalid_google_access_token_is_rejected(): void
    {
        $baselineUserCount = User::count();

        $this->mock(GoogleIdTokenVerifier::class, function ($mock) {
            $mock->shouldReceive('verifyAccessToken')->once()->with('bad-access-token')->andThrow(
                ValidationException::withMessages(['credential' => ['El token de Google proporcionado no es válido o expiró.']])
            );
        });

        $response = $this->postJson('/api/v1/auth/google', ['access_token' => 'bad-access-token']);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);
        $this->assertSame($baselineUserCount, User::count());
    }
}

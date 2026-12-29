<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\AccountCreatedVerificationMail;
use App\Mail\PasswordChangedMail;
use App\Mail\ResetPasswordMail;
use App\Models\User;
use Database\Seeders\PermissionAndRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetAndVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionAndRoleSeeder::class);
    }

    public function test_register_sends_verification_email_and_signed_link_verifies_user(): void
    {
        Mail::fake();

        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'name' => 'Elena Tostadora',
            'email' => 'elena@altabruma.test',
            'phone' => '9615551234',
            'password' => 'ClaveSegura123',
            'password_confirmation' => 'ClaveSegura123',
        ]);

        $registerResponse->assertStatus(201)
            ->assertJsonPath('verification_email_sent', true)
            ->assertJsonPath('user.is_email_verified', false);

        $capturedUrl = null;
        Mail::assertSent(AccountCreatedVerificationMail::class, function (AccountCreatedVerificationMail $mail) use (&$capturedUrl) {
            if ($mail->hasTo('elena@altabruma.test') && $mail->verificationUrl !== null) {
                $capturedUrl = $mail->verificationUrl;

                return str_contains($mail->verificationUrl, '/verificar-correo?');
            }

            return false;
        });

        $this->assertNotNull($capturedUrl);
        parse_str((string) parse_url($capturedUrl, PHP_URL_QUERY), $query);

        $verifyResponse = $this->postJson('/api/v1/auth/email/verify', [
            'id' => (int) $query['id'],
            'hash' => $query['hash'],
            'expires' => (int) $query['expires'],
            'signature' => $query['signature'],
        ]);

        $verifyResponse->assertStatus(200)
            ->assertJsonPath('already_verified', false)
            ->assertJsonPath('user.is_email_verified', true);

        $user = User::where('email', 'elena@altabruma.test')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);

        // Idempotent second call
        $secondResponse = $this->postJson('/api/v1/auth/email/verify', [
            'id' => (int) $query['id'],
            'hash' => $query['hash'],
            'expires' => (int) $query['expires'],
            'signature' => $query['signature'],
        ]);

        $secondResponse->assertStatus(200)
            ->assertJsonPath('already_verified', true)
            ->assertJsonPath('user.is_email_verified', true);
    }

    public function test_verify_email_rejects_tampered_signature_and_expired_link(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Luis Cliente',
            'email' => 'luis@altabruma.test',
            'password' => 'ClaveSegura123',
            'password_confirmation' => 'ClaveSegura123',
        ])->assertStatus(201);

        $capturedUrl = null;
        Mail::assertSent(AccountCreatedVerificationMail::class, function (AccountCreatedVerificationMail $mail) use (&$capturedUrl) {
            $capturedUrl = $mail->verificationUrl;

            return true;
        });

        parse_str((string) parse_url((string) $capturedUrl, PHP_URL_QUERY), $query);

        // Tampered signature
        $this->postJson('/api/v1/auth/email/verify', [
            'id' => (int) $query['id'],
            'hash' => $query['hash'],
            'expires' => (int) $query['expires'],
            'signature' => 'firma-invalida',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['signature']);

        // Expired timestamp
        $this->postJson('/api/v1/auth/email/verify', [
            'id' => (int) $query['id'],
            'hash' => $query['hash'],
            'expires' => now()->subHour()->timestamp,
            'signature' => $query['signature'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['signature']);
    }

    public function test_unverified_user_can_resend_verification_email(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create([
            'email' => 'pendiente@altabruma.test',
            'password' => Hash::make('ClaveSegura123'),
            'is_active' => true,
        ]);
        $user->assignRole('customer');

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/email/resend');

        $response->assertStatus(200)
            ->assertJsonPath('already_verified', false);

        Mail::assertSent(AccountCreatedVerificationMail::class, function (AccountCreatedVerificationMail $mail) {
            return $mail->hasTo('pendiente@altabruma.test') && $mail->verificationUrl !== null;
        });
    }

    public function test_full_password_reset_lifecycle_updates_password_revokes_tokens_and_invalidates_reset_token(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'email' => 'recuperar@altabruma.test',
            'password' => Hash::make('AntiguaClave123'),
            'is_active' => true,
        ]);
        $user->assignRole('customer');

        $existingToken = $user->createToken('old-device')->plainTextToken;
        $this->assertCount(1, $user->tokens);

        $forgotResponse = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'recuperar@altabruma.test',
        ]);

        $forgotResponse->assertStatus(200);

        $resetUrl = null;
        Mail::assertSent(ResetPasswordMail::class, function (ResetPasswordMail $mail) use (&$resetUrl) {
            if ($mail->hasTo('recuperar@altabruma.test')) {
                $resetUrl = $mail->resetUrl;

                return str_contains($mail->resetUrl, '/restablecer-contrasena?');
            }

            return false;
        });

        $this->assertNotNull($resetUrl);
        parse_str((string) parse_url((string) $resetUrl, PHP_URL_QUERY), $query);

        $resetResponse = $this->postJson('/api/v1/auth/reset-password', [
            'token' => $query['token'],
            'email' => $query['email'],
            'password' => 'NuevaClave456',
            'password_confirmation' => 'NuevaClave456',
        ]);

        $resetResponse->assertStatus(200);

        Mail::assertSent(PasswordChangedMail::class, function (PasswordChangedMail $mail) {
            return $mail->hasTo('recuperar@altabruma.test');
        });

        // Old Sanctum tokens revoked
        $this->assertCount(0, $user->fresh()->tokens);

        // Old password fails
        $this->postJson('/api/v1/auth/login', [
            'email' => 'recuperar@altabruma.test',
            'password' => 'AntiguaClave123',
        ])->assertStatus(422);

        // New password works
        $this->postJson('/api/v1/auth/login', [
            'email' => 'recuperar@altabruma.test',
            'password' => 'NuevaClave456',
        ])->assertStatus(200)
            ->assertJsonStructure(['token', 'user']);

        // Reusing same reset token fails
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $query['token'],
            'email' => $query['email'],
            'password' => 'OtraClave789',
            'password_confirmation' => 'OtraClave789',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['token']);
    }

    public function test_forgot_password_rejects_unknown_email_with_validation_error(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'noexiste@altabruma.test',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        Mail::assertNothingSent();
    }

    public function test_changing_email_in_profile_resets_verification_and_sends_new_confirmation_email(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'name' => 'Cliente Correo',
            'email' => 'anterior@altabruma.test',
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole('customer');

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson('/api/v1/account/profile', [
                'name' => 'Cliente Correo',
                'email' => 'corregido@altabruma.test',
                'phone' => '9611234567',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('user.email', 'corregido@altabruma.test')
            ->assertJsonPath('user.is_email_verified', false);

        $this->assertNull($user->fresh()->email_verified_at);

        Mail::assertSent(AccountCreatedVerificationMail::class, function (AccountCreatedVerificationMail $mail) {
            return $mail->hasTo('corregido@altabruma.test') && $mail->verificationUrl !== null;
        });
    }
}

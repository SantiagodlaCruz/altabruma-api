<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Mail\AccountCreatedVerificationMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class EmailVerificationService
{
    public function sign(int $userId, string $emailHash, int $expires): string
    {
        return hash_hmac(
            'sha256',
            "{$userId}|{$emailHash}|{$expires}",
            (string) config('app.key')
        );
    }

    public function buildVerificationUrl(User $user, int $ttlHours = 24): string
    {
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');
        $emailHash = sha1(strtolower($user->email));
        $expires = now()->addHours($ttlHours)->timestamp;
        $signature = $this->sign((int) $user->id, $emailHash, $expires);

        $query = http_build_query([
            'id' => $user->id,
            'hash' => $emailHash,
            'expires' => $expires,
            'signature' => $signature,
        ]);

        return "{$frontendUrl}/verificar-correo?{$query}";
    }

    /**
     * @return array{user: User, already_verified: bool}
     */
    public function verify(int $userId, string $hash, int $expires, string $signature): array
    {
        if ($expires < now()->timestamp) {
            throw ValidationException::withMessages([
                'signature' => ['El enlace de confirmación ha expirado. Solicita uno nuevo desde Mi Cuenta.'],
            ]);
        }

        $expectedSignature = $this->sign($userId, $hash, $expires);
        if (! hash_equals($expectedSignature, $signature)) {
            throw ValidationException::withMessages([
                'signature' => ['El enlace de confirmación no es válido.'],
            ]);
        }

        $user = User::find($userId);
        if (! $user || ! hash_equals(sha1(strtolower($user->email)), $hash)) {
            throw ValidationException::withMessages([
                'signature' => ['El enlace de confirmación no es válido.'],
            ]);
        }

        if ($user->email_verified_at !== null) {
            return [
                'user' => $user,
                'already_verified' => true,
            ];
        }

        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();

        return [
            'user' => $user->fresh(),
            'already_verified' => false,
        ];
    }

    public function sendVerificationEmail(User $user): void
    {
        $verificationUrl = $this->buildVerificationUrl($user);

        Mail::to($user->email)->send(new AccountCreatedVerificationMail($user, $verificationUrl));
    }

    public function sendWelcomeVerifiedEmail(User $user): void
    {
        Mail::to($user->email)->send(new AccountCreatedVerificationMail($user, null));
    }
}

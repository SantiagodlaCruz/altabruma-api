<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

class GoogleIdTokenVerifier
{
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const JWKS_CACHE_KEY = 'google_oauth_jwks';

    private const JWKS_CACHE_TTL_SECONDS = 3600;

    private const ALLOWED_ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /**
     * Verifica un ID Token de Google Identity Services y devuelve su payload decodificado.
     *
     * @return array{sub: string, email: string, email_verified: bool, name: ?string, picture: ?string}
     */
    public function verify(string $credential): array
    {
        $clientId = config('services.google.client_id');

        if (empty($clientId)) {
            throw ValidationException::withMessages([
                'credential' => ['El inicio de sesión con Google no está disponible en este momento.'],
            ]);
        }

        try {
            $jwks = $this->getJwks();
            $keys = JWK::parseKeySet($jwks);
            $payload = (array) JWT::decode($credential, $keys);
        } catch (Throwable $e) {
            throw ValidationException::withMessages([
                'credential' => ['No pudimos verificar tu cuenta de Google. Intenta de nuevo.'],
            ]);
        }

        $issuer = (string) ($payload['iss'] ?? '');
        $audience = (string) ($payload['aud'] ?? '');
        $expiresAt = (int) ($payload['exp'] ?? 0);
        $emailVerified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $subject = (string) ($payload['sub'] ?? '');
        $email = (string) ($payload['email'] ?? '');

        if (
            ! in_array($issuer, self::ALLOWED_ISSUERS, true)
            || $audience !== $clientId
            || $expiresAt <= now()->timestamp
            || $subject === ''
            || $email === ''
            || ! $emailVerified
        ) {
            throw ValidationException::withMessages([
                'credential' => ['El token de Google proporcionado no es válido o expiró.'],
            ]);
        }

        return [
            'sub' => $subject,
            'email' => $email,
            'email_verified' => $emailVerified,
            'name' => $payload['name'] ?? null,
            'picture' => $payload['picture'] ?? null,
        ];
    }

    /**
     * Verifica un access_token emitido por Google Identity Services OAuth2 Token Client.
     *
     * @return array{sub: string, email: string, email_verified: bool, name: ?string, picture: ?string}
     */
    public function verifyAccessToken(string $accessToken): array
    {
        $clientId = config('services.google.client_id');

        if (empty($clientId)) {
            throw ValidationException::withMessages([
                'credential' => ['El inicio de sesión con Google no está disponible en este momento.'],
            ]);
        }

        try {
            $tokenInfoResponse = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', [
                'access_token' => $accessToken,
            ]);
        } catch (Throwable $e) {
            throw ValidationException::withMessages([
                'credential' => ['No pudimos verificar tu cuenta de Google. Intenta de nuevo.'],
            ]);
        }

        if (! $tokenInfoResponse->successful()) {
            throw ValidationException::withMessages([
                'credential' => ['El token de Google proporcionado no es válido o expiró.'],
            ]);
        }

        $tokenInfo = $tokenInfoResponse->json();
        $audience = (string) ($tokenInfo['aud'] ?? '');
        $expiresIn = (int) ($tokenInfo['expires_in'] ?? 0);

        if ($audience !== $clientId || $expiresIn <= 0) {
            throw ValidationException::withMessages([
                'credential' => ['El token de Google proporcionado no es válido o expiró.'],
            ]);
        }

        try {
            $userInfoResponse = Http::timeout(10)
                ->withToken($accessToken)
                ->get('https://www.googleapis.com/oauth2/v3/userinfo');
        } catch (Throwable $e) {
            throw ValidationException::withMessages([
                'credential' => ['No pudimos obtener los datos de tu cuenta de Google. Intenta de nuevo.'],
            ]);
        }

        if (! $userInfoResponse->successful()) {
            throw ValidationException::withMessages([
                'credential' => ['No pudimos obtener los datos de tu cuenta de Google. Intenta de nuevo.'],
            ]);
        }

        $userInfo = $userInfoResponse->json();
        $subject = (string) ($userInfo['sub'] ?? '');
        $email = (string) ($userInfo['email'] ?? '');
        $emailVerified = filter_var($userInfo['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($subject === '' || $email === '' || ! $emailVerified) {
            throw ValidationException::withMessages([
                'credential' => ['Tu cuenta de Google debe tener un correo electrónico verificado.'],
            ]);
        }

        return [
            'sub' => $subject,
            'email' => $email,
            'email_verified' => $emailVerified,
            'name' => $userInfo['name'] ?? null,
            'picture' => $userInfo['picture'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getJwks(): array
    {
        return Cache::remember(self::JWKS_CACHE_KEY, self::JWKS_CACHE_TTL_SECONDS, function (): array {
            return Http::get(self::JWKS_URL)->throw()->json();
        });
    }
}

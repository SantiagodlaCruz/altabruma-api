<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\ConvertGuestOrderToUserAction;
use App\Actions\Auth\MergeGuestCartAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ConvertGuestOrderRequest;
use App\Http\Requests\Api\V1\Auth\ForgotPasswordRequest;
use App\Http\Requests\Api\V1\Auth\GoogleAuthRequest;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Requests\Api\V1\Auth\ResetPasswordRequest;
use App\Http\Requests\Api\V1\Auth\VerifyEmailRequest;
use App\Http\Resources\Api\V1\Auth\UserResource;
use App\Mail\PasswordChangedMail;
use App\Mail\ResetPasswordMail;
use App\Models\User;
use App\Services\Auth\EmailVerificationService;
use App\Services\Auth\GoogleIdTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function register(
        RegisterRequest $request,
        MergeGuestCartAction $mergeCartAction,
        EmailVerificationService $verificationService
    ): JsonResponse {
        $email = strtolower(trim((string) $request->validated('email')));

        $user = User::create([
            'name' => trim((string) $request->validated('name')),
            'email' => $email,
            'phone' => $request->validated('phone'),
            'password' => Hash::make((string) $request->validated('password')),
            'is_active' => true,
        ]);

        $user->assignRole('customer');

        // Fusionar carrito si el cliente venía navegando como invitado
        $guestToken = $request->header('X-Guest-Cart-Token');
        $mergeCartAction->execute($user, $guestToken);

        $verificationSent = false;
        try {
            $verificationService->sendVerificationEmail($user);
            $verificationSent = true;
        } catch (Throwable $e) {
            Log::warning('No se pudo enviar correo de verificación tras registro', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        $user->loadMissing(['priceList', 'roles', 'permissions', 'avatarAttachment']);

        return response()->json([
            'message' => $verificationSent
                ? 'Usuario registrado exitosamente. Revisa tu correo para confirmar tu cuenta.'
                : 'Usuario registrado exitosamente.',
            'user' => new UserResource($user),
            'token' => $token,
            'verification_email_sent' => $verificationSent,
        ], 201);
    }

    public function login(LoginRequest $request, MergeGuestCartAction $mergeCartAction): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first();

        if (! $user || ! Hash::check($request->validated('password'), $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Las credenciales proporcionadas son incorrectas.'],
            ]);
        }

        if (! $user->is_active) {
            return response()->json([
                'error' => 'account_inactive',
                'message' => 'Tu cuenta ha sido desactivada. Comunícate con atención a clientes.',
            ], 403);
        }

        $guestToken = $request->header('X-Guest-Cart-Token');
        $mergeCartAction->execute($user, $guestToken);

        $token = $user->createToken('auth_token')->plainTextToken;

        $user->loadMissing(['priceList', 'roles', 'permissions', 'avatarAttachment']);

        return response()->json([
            'message' => 'Sesión iniciada correctamente.',
            'user' => new UserResource($user),
            'token' => $token,
        ]);
    }

    public function googleLogin(
        GoogleAuthRequest $request,
        GoogleIdTokenVerifier $verifier,
        MergeGuestCartAction $mergeCartAction,
        EmailVerificationService $verificationService
    ): JsonResponse {
        $accessToken = $request->validated('access_token');
        $payload = is_string($accessToken) && $accessToken !== ''
            ? $verifier->verifyAccessToken($accessToken)
            : $verifier->verify((string) $request->validated('credential'));

        $email = strtolower(trim($payload['email']));
        $user = User::where('google_id', $payload['sub'])->first();
        $isNewUser = false;

        if (! $user) {
            $user = User::where('email', $email)->first();

            if ($user) {
                $user->google_id = $payload['sub'];
                $user->avatar_url = $payload['picture'] ?? $user->avatar_url;

                if ($user->email_verified_at === null) {
                    $user->email_verified_at = now();
                }

                $user->save();
            } else {
                $user = User::create([
                    'name' => $payload['name'] ?: explode('@', $email)[0],
                    'email' => $email,
                    'google_id' => $payload['sub'],
                    'avatar_url' => $payload['picture'],
                    'password' => Hash::make(Str::random(32)),
                    'is_active' => true,
                ]);
                $user->forceFill(['email_verified_at' => now()])->save();

                $user->assignRole('customer');
                $isNewUser = true;

                try {
                    $verificationService->sendWelcomeVerifiedEmail($user);
                } catch (Throwable $e) {
                    Log::warning('No se pudo enviar correo de bienvenida tras registro con Google', [
                        'user_id' => $user->id,
                        'email' => $user->email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        } elseif (! empty($payload['picture']) && $user->avatar_url !== $payload['picture']) {
            $user->forceFill(['avatar_url' => $payload['picture']])->save();
        }

        if (! $user->is_active) {
            return response()->json([
                'error' => 'account_inactive',
                'message' => 'Tu cuenta ha sido desactivada. Comunícate con atención a clientes.',
            ], 403);
        }

        $guestToken = $request->header('X-Guest-Cart-Token');
        $mergeCartAction->execute($user, $guestToken);

        $token = $user->createToken('auth_token')->plainTextToken;

        $user->loadMissing(['priceList', 'roles', 'permissions', 'avatarAttachment']);

        return response()->json([
            'message' => $isNewUser
                ? 'Cuenta creada correctamente con Google.'
                : 'Sesión iniciada correctamente.',
            'user' => new UserResource($user),
            'token' => $token,
            'is_new_user' => $isNewUser,
        ], $isNewUser ? 201 : 200);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $user?->loadMissing(['priceList', 'roles', 'permissions', 'avatarAttachment']);

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user) {
            $user->currentAccessToken()?->delete();
        }

        return response()->json([
            'message' => 'Sesión cerrada correctamente.',
        ]);
    }

    public function convertGuestOrder(
        ConvertGuestOrderRequest $request,
        ConvertGuestOrderToUserAction $action,
        EmailVerificationService $verificationService
    ): JsonResponse {
        $result = $action->execute(
            publicTrackingToken: $request->validated('public_tracking_token'),
            password: $request->validated('password')
        );

        try {
            $verificationService->sendWelcomeVerifiedEmail($result['user']);
        } catch (Throwable $e) {
            Log::warning('No se pudo enviar correo de bienvenida tras convertir pedido invitado', [
                'user_id' => $result['user']->id,
                'email' => $result['user']->email,
                'error' => $e->getMessage(),
            ]);
        }

        $result['user']->loadMissing(['priceList', 'roles', 'permissions', 'avatarAttachment']);

        return response()->json([
            'message' => 'Cuenta creada y pedido vinculado exitosamente.',
            'user' => new UserResource($result['user']),
            'token' => $result['token'],
            'order_number' => $result['order']->order_number,
        ], 201);
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->validated('email')));
        $user = User::where('email', $email)->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'email' => ['No encontramos ninguna cuenta registrada con ese correo electrónico.'],
            ]);
        }

        if (! $user->is_active) {
            return response()->json([
                'error' => 'account_inactive',
                'message' => 'Tu cuenta ha sido desactivada. Comunícate con atención a clientes.',
            ], 403);
        }

        $broker = Password::broker();
        if ($broker->getRepository()->recentlyCreatedToken($user)) {
            throw ValidationException::withMessages([
                'email' => ['Ya enviamos un enlace a este correo hace unos segundos. Revisa tu bandeja o espera un minuto para solicitar otro.'],
            ]);
        }

        $token = $broker->createToken($user);
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');
        $resetUrl = "{$frontendUrl}/restablecer-contrasena?token=" . urlencode($token) . '&email=' . urlencode($user->email);

        try {
            Mail::to($user->email)->send(new ResetPasswordMail($user, $resetUrl));
        } catch (Throwable $e) {
            Log::error('Error al enviar correo de restablecimiento de contraseña', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'message' => 'Te enviamos un enlace para restablecer tu contraseña. Revisa tu bandeja de entrada.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $credentials = [
            'email' => strtolower(trim((string) $request->validated('email'))),
            'password' => (string) $request->validated('password'),
            'password_confirmation' => (string) $request->validated('password_confirmation'),
            'token' => (string) $request->validated('token'),
        ];

        $resetUser = null;

        $status = Password::broker()->reset(
            $credentials,
            function (User $user, string $password) use (&$resetUser): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();
                $resetUser = $user;
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            $errorMessage = match ($status) {
                Password::INVALID_TOKEN => 'El enlace para restablecer la contraseña no es válido o ya expiró. Solicita uno nuevo.',
                Password::INVALID_USER => 'No encontramos una cuenta activa asociada a ese correo.',
                default => 'No fue posible restablecer tu contraseña. Intenta nuevamente.',
            };

            throw ValidationException::withMessages([
                'token' => [$errorMessage],
            ]);
        }

        if ($resetUser instanceof User) {
            try {
                Mail::to($resetUser->email)->send(new PasswordChangedMail($resetUser));
            } catch (Throwable $e) {
                Log::warning('No se pudo enviar correo de confirmación de cambio de contraseña', [
                    'user_id' => $resetUser->id,
                    'email' => $resetUser->email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => 'Tu contraseña ha sido restablecida correctamente. Ya puedes iniciar sesión.',
        ]);
    }

    public function verifyEmail(
        VerifyEmailRequest $request,
        EmailVerificationService $verificationService
    ): JsonResponse {
        $result = $verificationService->verify(
            userId: (int) $request->validated('id'),
            hash: (string) $request->validated('hash'),
            expires: (int) $request->validated('expires'),
            signature: (string) $request->validated('signature'),
        );

        return response()->json([
            'message' => $result['already_verified']
                ? 'Tu correo electrónico ya estaba confirmado.'
                : 'Tu correo electrónico ha sido confirmado correctamente.',
            'already_verified' => $result['already_verified'],
            'user' => new UserResource($result['user']),
        ]);
    }

    public function resendVerificationEmail(
        Request $request,
        EmailVerificationService $verificationService
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json([
                'message' => 'Tu correo electrónico ya está confirmado.',
                'already_verified' => true,
            ]);
        }

        try {
            $verificationService->sendVerificationEmail($user);
        } catch (Throwable $e) {
            Log::error('Error al reenviar correo de confirmación', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'No pudimos enviar el correo en este momento. Intenta de nuevo en unos minutos.',
            ], 502);
        }

        return response()->json([
            'message' => 'Te reenviamos el correo de confirmación. Revisa tu bandeja de entrada.',
            'already_verified' => false,
        ]);
    }
}


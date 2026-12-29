<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Auth\UserResource;
use App\Services\Auth\EmailVerificationService;
use App\Services\Storage\AttachmentService;
use App\Support\Uploads\AttachmentRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AccountProfileController extends Controller
{
    public function updateProfile(Request $request, EmailVerificationService $verificationService): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'regex:/^\d{10}$/'],
        ], [
            'name.required' => 'El nombre es requerido.',
            'email.required' => 'El correo electrónico es requerido.',
            'email.email' => 'Ingresa un correo electrónico válido.',
            'email.unique' => 'Este correo electrónico ya está registrado en otra cuenta.',
            'phone.regex' => 'El teléfono debe tener exactamente 10 dígitos numéricos.',
        ]);

        $newEmail = strtolower(trim($validated['email']));
        $emailChanged = $newEmail !== strtolower((string) $user->email);

        $user->update([
            'name' => trim($validated['name']),
            'email' => $newEmail,
            'phone' => ! empty($validated['phone']) ? $validated['phone'] : null,
        ]);

        if ($emailChanged) {
            $user->forceFill([
                'email_verified_at' => null,
            ])->save();

            try {
                $verificationService->sendVerificationEmail($user);
            } catch (Throwable $e) {
                Log::warning('No se pudo enviar correo de verificación tras cambio de correo en perfil', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => $emailChanged
                ? 'Perfil actualizado. Enviamos un nuevo enlace de confirmación a tu correo.'
                : 'Perfil actualizado correctamente.',
            'user' => new UserResource($user->fresh()->load('priceList', 'roles', 'permissions', 'avatarAttachment')),
        ]);
    }

    public function uploadAvatar(Request $request, AttachmentService $attachments): JsonResponse
    {
        $validated = $request->validate([
            'photo' => AttachmentRules::photo(),
        ]);

        $user = $request->user();

        $attachments->store(
            file: $validated['photo'],
            attachable: $user,
            collection: 'avatar',
            replace: true,
            visibility: 'public',
            uploadedByUserId: $user->id,
        );

        return response()->json([
            'message' => 'Foto de perfil actualizada correctamente.',
            'user' => new UserResource($user->fresh()->load('priceList', 'roles', 'permissions', 'avatarAttachment')),
        ]);
    }

    public function deleteAvatar(Request $request, AttachmentService $attachments): JsonResponse
    {
        $user = $request->user();

        foreach ($user->attachmentsIn('avatar')->get() as $attachment) {
            $attachments->delete($attachment);
        }

        return response()->json([
            'message' => 'Foto de perfil eliminada.',
            'user' => new UserResource($user->fresh()->load('priceList', 'roles', 'permissions', 'avatarAttachment')),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:64', 'confirmed', 'regex:/^(?=.*[A-Za-z])(?=.*\d).+$/'],
        ], [
            'current_password.required' => 'Ingresa tu contraseña actual.',
            'password.required' => 'Ingresa tu nueva contraseña.',
            'password.min' => 'La nueva contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'Las contraseñas nuevas no coinciden.',
            'password.regex' => 'La nueva contraseña debe incluir al menos una letra y un número.',
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['La contraseña actual es incorrecta.'],
            ]);
        }

        $user->update([
            'password' => $validated['password'],
        ]);

        return response()->json([
            'message' => 'Contraseña actualizada correctamente.',
        ]);
    }
}

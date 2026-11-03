<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\ConvertGuestOrderToUserAction;
use App\Actions\Auth\MergeGuestCartAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ConvertGuestOrderRequest;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Resources\Api\V1\Auth\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, MergeGuestCartAction $mergeCartAction): JsonResponse
    {
        $user = User::create([
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'phone' => $request->validated('phone'),
            'password' => Hash::make($request->validated('password')),
            'is_active' => true,
        ]);

        $user->assignRole('customer');

        // Fusionar carrito si el cliente venía navegando como invitado
        $guestToken = $request->header('X-Guest-Cart-Token');
        $mergeCartAction->execute($user, $guestToken);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Usuario registrado exitosamente.',
            'user' => new UserResource($user),
            'token' => $token,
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

        return response()->json([
            'message' => 'Sesión iniciada correctamente.',
            'user' => new UserResource($user),
            'token' => $token,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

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

    public function convertGuestOrder(ConvertGuestOrderRequest $request, ConvertGuestOrderToUserAction $action): JsonResponse
    {
        $result = $action->execute(
            publicTrackingToken: $request->validated('public_tracking_token'),
            password: $request->validated('password')
        );

        return response()->json([
            'message' => 'Cuenta creada y pedido vinculado exitosamente.',
            'user' => new UserResource($result['user']),
            'token' => $result['token'],
            'order_number' => $result['order']->order_number,
        ], 201);
    }
}


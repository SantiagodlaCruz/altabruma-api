<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Address;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountAddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $addresses = $request->user()
            ->addresses()
            ->orderByDesc('is_default_shipping')
            ->latest('id')
            ->get();

        return response()->json([
            'addresses' => $addresses,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $this->validateAddress($request);

        $address = DB::transaction(function () use ($user, $validated): Address {
            $hasExisting = $user->addresses()->exists();
            $makeDefault = ! $hasExisting || (bool) ($validated['is_default_shipping'] ?? false);

            if ($makeDefault) {
                $user->addresses()->update(['is_default_shipping' => false]);
            }

            return $user->addresses()->create([
                'label' => ! empty($validated['label']) ? trim($validated['label']) : null,
                'recipient_name' => trim($validated['recipient_name']),
                'recipient_phone' => $validated['recipient_phone'],
                'street' => trim($validated['street']),
                'ext_number' => trim($validated['ext_number']),
                'int_number' => ! empty($validated['int_number']) ? trim($validated['int_number']) : null,
                'neighborhood' => trim($validated['neighborhood']),
                'city' => trim($validated['city']),
                'municipality' => trim(! empty($validated['municipality']) ? $validated['municipality'] : $validated['city']),
                'state_code' => strtoupper(trim($validated['state_code'])),
                'state_name' => trim($validated['state_name']),
                'postal_code' => $validated['postal_code'],
                'country_code' => 'MX',
                'delivery_references' => ! empty($validated['delivery_references']) ? trim($validated['delivery_references']) : null,
                'is_default_shipping' => $makeDefault,
            ]);
        });

        return response()->json([
            'message' => 'Dirección guardada correctamente.',
            'address' => $address,
        ], 201);
    }

    public function update(Request $request, Address $address): JsonResponse
    {
        $user = $request->user();
        abort_if($address->user_id !== $user->id, 404);

        $validated = $this->validateAddress($request);

        $updated = DB::transaction(function () use ($user, $address, $validated): Address {
            $makeDefault = array_key_exists('is_default_shipping', $validated)
                ? (bool) $validated['is_default_shipping']
                : $address->is_default_shipping;

            if ($makeDefault && ! $address->is_default_shipping) {
                $user->addresses()->where('id', '!=', $address->id)->update(['is_default_shipping' => false]);
            }

            $address->update([
                'label' => ! empty($validated['label']) ? trim($validated['label']) : null,
                'recipient_name' => trim($validated['recipient_name']),
                'recipient_phone' => $validated['recipient_phone'],
                'street' => trim($validated['street']),
                'ext_number' => trim($validated['ext_number']),
                'int_number' => ! empty($validated['int_number']) ? trim($validated['int_number']) : null,
                'neighborhood' => trim($validated['neighborhood']),
                'city' => trim($validated['city']),
                'municipality' => trim(! empty($validated['municipality']) ? $validated['municipality'] : $validated['city']),
                'state_code' => strtoupper(trim($validated['state_code'])),
                'state_name' => trim($validated['state_name']),
                'postal_code' => $validated['postal_code'],
                'delivery_references' => ! empty($validated['delivery_references']) ? trim($validated['delivery_references']) : null,
                'is_default_shipping' => $makeDefault,
            ]);

            return $address->fresh();
        });

        return response()->json([
            'message' => 'Dirección actualizada correctamente.',
            'address' => $updated,
        ]);
    }

    public function setDefault(Request $request, Address $address): JsonResponse
    {
        $user = $request->user();
        abort_if($address->user_id !== $user->id, 404);

        DB::transaction(function () use ($user, $address): void {
            $user->addresses()->update(['is_default_shipping' => false]);
            $address->update(['is_default_shipping' => true]);
        });

        return response()->json([
            'message' => 'Dirección predeterminada actualizada.',
            'address' => $address->fresh(),
        ]);
    }

    public function destroy(Request $request, Address $address): JsonResponse
    {
        $user = $request->user();
        abort_if($address->user_id !== $user->id, 404);

        DB::transaction(function () use ($user, $address): void {
            $wasDefault = $address->is_default_shipping;
            $address->delete();

            if ($wasDefault) {
                $nextAddress = $user->addresses()->latest('id')->first();
                if ($nextAddress) {
                    $nextAddress->update(['is_default_shipping' => true]);
                }
            }
        });

        return response()->json([
            'message' => 'Dirección eliminada correctamente.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAddress(Request $request): array
    {
        return $request->validate([
            'label' => ['nullable', 'string', 'max:80'],
            'recipient_name' => ['required', 'string', 'min:2', 'max:150'],
            'recipient_phone' => ['required', 'string', 'regex:/^\d{10}$/'],
            'street' => ['required', 'string', 'min:3', 'max:150'],
            'ext_number' => ['required', 'string', 'max:30'],
            'int_number' => ['nullable', 'string', 'max:30'],
            'neighborhood' => ['required', 'string', 'min:2', 'max:120'],
            'city' => ['required', 'string', 'min:2', 'max:100'],
            'municipality' => ['nullable', 'string', 'max:100'],
            'state_code' => ['required', 'string', 'max:10'],
            'state_name' => ['required', 'string', 'max:100'],
            'postal_code' => ['required', 'string', 'regex:/^\d{5}$/'],
            'delivery_references' => ['nullable', 'string', 'max:255'],
            'is_default_shipping' => ['sometimes', 'boolean'],
        ], [
            'recipient_name.required' => 'Ingresa el nombre de quien recibe.',
            'recipient_phone.required' => 'El teléfono de entrega es requerido.',
            'recipient_phone.regex' => 'El teléfono de entrega debe tener 10 dígitos numéricos.',
            'street.required' => 'La calle es requerida.',
            'ext_number.required' => 'El número exterior es requerido.',
            'neighborhood.required' => 'La colonia es requerida.',
            'city.required' => 'La ciudad o municipio es requerido.',
            'state_code.required' => 'Selecciona un estado.',
            'state_name.required' => 'El nombre del estado es requerido.',
            'postal_code.required' => 'El código postal es requerido.',
            'postal_code.regex' => 'El código postal debe tener exactamente 5 dígitos numéricos.',
        ]);
    }
}

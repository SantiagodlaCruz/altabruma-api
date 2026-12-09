<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Services\PostalCodeLookupService;
use Illuminate\Http\JsonResponse;

class PostalCodeController extends Controller
{
    public function show(string $postalCode, PostalCodeLookupService $lookupService): JsonResponse
    {
        if (! preg_match('/^\d{5}$/', $postalCode)) {
            return response()->json([
                'message' => 'El código postal debe tener exactamente 5 dígitos numéricos.',
                'errors' => [
                    'postal_code' => ['El código postal debe tener exactamente 5 dígitos numéricos.'],
                ],
            ], 422);
        }

        $data = $lookupService->lookup($postalCode);

        if ($data === null) {
            return response()->json([
                'message' => 'No se encontró información para el código postal proporcionado.',
            ], 404);
        }

        return response()->json($data);
    }
}

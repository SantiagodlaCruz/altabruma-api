<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\ProductResource;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProductController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $isWholesaleUser = $user && $user->price_list_id && $user->wholesale_approved_at;

        $products = Product::with(['coffeeOrigin', 'variants.grindType', 'images', 'categories'])
            ->where('is_active', true)
            // Si el cliente no es mayorista, ocultar productos exclusivos B2B
            ->when(! $isWholesaleUser, fn ($q) => $q->where('is_wholesale_only', false))
            // Filtro por tipo de producto (coffee, accessory, bundle)
            ->when($request->filled('type'), fn ($q) => $q->where('product_type', $request->query('type')))
            // Filtro por categoría (slug)
            ->when($request->filled('category'), function ($q) use ($request) {
                $q->whereHas('categories', fn ($cat) => $cat->where('slug', $request->query('category')));
            })
            // Filtro por origen (ID o estado ej. Chiapas, Oaxaca)
            ->when($request->filled('origin_id'), fn ($q) => $q->where('coffee_origin_id', $request->query('origin_id')))
            ->when($request->filled('origin_state'), function ($q) use ($request) {
                $q->whereHas('coffeeOrigin', fn ($orig) => $orig->where('state', 'like', "%{$request->query('origin_state')}%"));
            })
            // Filtro por nivel de tueste
            ->when($request->filled('roast_level'), fn ($q) => $q->where('roast_level', $request->query('roast_level')))
            // Filtro por calidad SCA (ej. mínimo 85 puntos)
            ->when($request->filled('min_sca_score'), fn ($q) => $q->where('sca_score', '>=', (float) $request->query('min_sca_score')))
            // Filtro por molienda
            ->when($request->filled('grind_type_id'), function ($q) use ($request) {
                $q->whereHas('variants', fn ($v) => $v->where('grind_type_id', $request->query('grind_type_id')));
            })
            // Búsqueda por texto (nombre, notas de cata)
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = "%{$request->query('q')}%";
                $q->where(function ($sub) use ($term) {
                    $sub->where('name', 'like', $term)
                        ->orWhere('short_description', 'like', $term)
                        ->orWhere('description', 'like', $term);
                });
            })
            // Destacados primero
            ->orderBy('is_featured', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($request->integer('per_page', 12));

        return ProductResource::collection($products);
    }

    public function show(string $slug): JsonResponse
    {
        $product = Product::with(['coffeeOrigin', 'variants.grindType', 'images', 'categories'])
            ->where('slug', $slug)
            ->where('is_active', true)
            ->firstOrFail();

        return response()->json([
            'product' => new ProductResource($product),
        ]);
    }
}


<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CoffeeOriginResource;
use App\Http\Resources\Api\V1\Catalog\GrindTypeResource;
use App\Models\Category;
use App\Models\CoffeeOrigin;
use App\Models\GrindType;
use Illuminate\Http\JsonResponse;

class CatalogLookupController extends Controller
{
    public function origins(): JsonResponse
    {
        $origins = CoffeeOrigin::where('is_active', true)->orderBy('name')->get();

        return response()->json([
            'origins' => CoffeeOriginResource::collection($origins),
        ]);
    }

    public function grindTypes(): JsonResponse
    {
        $grinds = GrindType::where('is_active', true)->orderBy('sort_order')->get();

        return response()->json([
            'grind_types' => GrindTypeResource::collection($grinds),
        ]);
    }

    public function categories(): JsonResponse
    {
        $categories = Category::where('is_active', true)
            ->whereNull('parent_id')
            ->with('children')
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'categories' => $categories,
        ]);
    }
}


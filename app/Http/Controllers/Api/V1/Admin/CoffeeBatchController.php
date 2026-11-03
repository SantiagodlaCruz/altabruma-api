<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Inventory\CoffeeBatchResource;
use App\Models\CoffeeBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CoffeeBatchController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $batches = CoffeeBatch::with(['inventoryItem', 'parentGreenBatch', 'roastedBy'])
            ->when($request->boolean('available_only', false), fn ($q) => $q->available())
            ->when($request->filled('roast_level'), fn ($q) => $q->where('roast_level', $request->query('roast_level')))
            ->orderBy('roasted_at', 'desc')
            ->paginate($request->integer('per_page', 20));

        return CoffeeBatchResource::collection($batches);
    }
}


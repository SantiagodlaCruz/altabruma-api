<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Models\Order;
use Illuminate\Support\Facades\DB;

class GenerateOrderNumberAction
{
    public function execute(): string
    {
        $year = date('Y');
        $prefix = "CAF-{$year}-";

        return DB::transaction(function () use ($prefix) {
            $latestOrder = Order::where('order_number', 'like', "{$prefix}%")
                ->lockForUpdate()
                ->orderBy('id', 'desc')
                ->first();

            $nextSequence = 1;
            if ($latestOrder && preg_match('/-(\d+)$/', $latestOrder->order_number, $matches)) {
                $nextSequence = ((int) $matches[1]) + 1;
            }

            return $prefix . str_pad((string) $nextSequence, 5, '0', STR_PAD_LEFT);
        });
    }
}


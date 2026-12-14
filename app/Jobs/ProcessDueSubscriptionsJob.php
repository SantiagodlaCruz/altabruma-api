<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Subscriptions\SubscriptionEngineService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessDueSubscriptionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(SubscriptionEngineService $engine): void
    {
        $engine->processDueSubscriptions();
    }
}

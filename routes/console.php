<?php

use App\Services\Subscriptions\SubscriptionEngineService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('subscriptions:process-due', function (SubscriptionEngineService $engine) {
    $summary = $engine->processDueSubscriptions();

    $this->info(sprintf(
        'Suscripciones procesadas: %d (Exitosas: %d, Fallidas: %d, Omitidas: %d)',
        $summary['processed'],
        $summary['succeeded'],
        $summary['failed'],
        $summary['skipped']
    ));
})->purpose('Procesar y cobrar suscripciones activas vencidas hasta hoy');

Schedule::command('subscriptions:process-due')->dailyAt('07:00');

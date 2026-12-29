<?php

declare(strict_types=1);

namespace App\Providers;

use App\Mail\Transports\BrevoMailTransport;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // El Super Admin tiene acceso total por bypass de Gate
        Gate::before(function ($user, string $ability): ?bool {
            if ($user instanceof User && $user->hasRole('super_admin')) {
                return true;
            }
            return null;
        });

        // Transporte nativo para Brevo Transactional Email API v3 (HTTPS)
        Mail::extend('brevo', function (array $config = []): BrevoMailTransport {
            return new BrevoMailTransport(
                apiKey: config('services.brevo.key'),
                endpoint: (string) config('services.brevo.endpoint', 'https://api.brevo.com/v3/smtp/email'),
            );
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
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
    }
}

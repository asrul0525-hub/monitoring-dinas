<?php

namespace App\Providers;

use App\Models\User;
use App\Monitoring\FakeMonitor;
use App\Monitoring\LiveMonitor;
use App\Monitoring\Monitor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Monitor::class, function ($app) {
            $driver = config('monitoring.driver', 'live');

            return $driver === 'fake'
                ? $app->make(FakeMonitor::class)
                : $app->make(LiveMonitor::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        Gate::define('manage-instansi', static fn (User $user): bool => $user->role === User::ROLE_ADMIN);
        Gate::define('run-checks', static fn (User $user): bool => in_array($user->role, [User::ROLE_ADMIN, User::ROLE_OPERATOR], true));

        RateLimiter::for('cek-semua', static fn (Request $request) => Limit::perMinutes(10, 1)->by('global'));

        RateLimiter::for('cek-satuan', static function (Request $request) {
            $instansi = $request->route('instansi');
            $instansiId = is_object($instansi) ? $instansi->getKey() : (string) $instansi;

            return [
                Limit::perMinute(10)->by('user:'.($request->user()?->id ?? $request->ip())),
                Limit::perMinute(2)->by('instansi:'.$instansiId),
            ];
        });
    }
}

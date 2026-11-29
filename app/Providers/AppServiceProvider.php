<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        // Paksa skema HTTPS pada URL yang dihasilkan aplikasi jika APP_URL menggunakan HTTPS
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Gate::define('manage-backups', fn (User $user): bool => $user->isAdmin());
        Gate::define('view-reports', fn (User $user): bool => $user->isAdmin());

        // Cegah N+1 query secara otomatis pada lingkungan non-production
        Model::preventLazyLoading(! $this->app->isProduction());

        // Standar panjang password aplikasi sesuai NIST SP 800-63B Rev. 4 (15-64 karakter)
        Password::defaults(function () {
            return Password::min(15)->max(64);
        });

        // Kunci domain tautan reset password ke APP_URL kanonik untuk mencegah Host Header Poisoning
        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            $baseUrl = rtrim((string) config('app.url', 'http://localhost'), '/');
            $relativePath = route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false);

            return $baseUrl.$relativePath;
        });
    }
}

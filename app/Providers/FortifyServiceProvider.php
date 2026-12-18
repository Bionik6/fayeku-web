<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Fortify::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $throttleKey = mb_strtolower((string) $request->input('email', '')).'|'.$request->ip();

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('magic-link', function (Request $request) {
            $throttleKey = mb_strtolower((string) $request->input('email', '')).'|'.$request->ip();

            return Limit::perMinutes(15, 3)->by($throttleKey);
        });

        /*
         * Plafond global par IP sur la connexion, en plus du throttle par
         * couple email|IP du LoginController : bloque le credential stuffing
         * qui fait tourner des milliers d'emails depuis une même machine.
         */
        RateLimiter::for('login-ip', fn (Request $request): Limit => Limit::perMinute(30)->by($request->ip()));

        /*
         * Mot de passe oublié : chaque appel envoie un e-mail. Limite par
         * adresse (anti email-bombing d'une victime) et par IP (anti-scan).
         */
        RateLimiter::for('password-reset-link', fn (Request $request): array => [
            Limit::perMinutes(15, 3)->by('email:'.mb_strtolower((string) $request->input('email', ''))),
            Limit::perMinute(10)->by('ip:'.$request->ip()),
        ]);

        /*
         * Inscription : crée un compte et envoie un code OTP à l'adresse
         * saisie — vecteur de création de comptes en masse et d'email bombing.
         */
        RateLimiter::for('register', fn (Request $request): array => [
            Limit::perMinute(5)->by('ip-minute:'.$request->ip()),
            Limit::perHour(20)->by('ip-hour:'.$request->ip()),
        ]);

        /*
         * Soumissions porteuses d'un token secret (reset de mot de passe,
         * activation cabinet) : freine toute tentative de force brute.
         */
        RateLimiter::for('auth-token', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip()));

        /*
         * Code OTP à 6 chiffres : le plafond de tentatives par code ne suffit
         * pas, puisqu'un renvoi en génère un nouveau. On borne donc aussi les
         * vérifications et les renvois par utilisateur.
         */
        RateLimiter::for('otp-verify', fn (Request $request): Limit => Limit::perMinute(5)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('otp-resend', fn (Request $request): Limit => Limit::perHour(10)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}

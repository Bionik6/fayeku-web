<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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
        $this->configureDefaults();
        $this->configureDemoMode();
        $this->configureRateLimiting();
    }

    /**
     * Limite le débit des PDF publics (URLs courtes partagées par SMS/WhatsApp).
     *
     * Ces routes ne sont pas authentifiées : le `public_code` aléatoire de 8
     * caractères tient lieu de secret. Le throttle empêche l'énumération, le
     * scraping et le déni de service de documents financiers par un anonyme,
     * tout en restant large pour un usage humain légitime.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('public-pdf', fn (Request $request): Limit => Limit::perMinute(30)->by($request->ip()));

        // Formulaires publics qui déclenchent des e-mails (contact, candidature
        // cabinet) : limite l'inondation de la boîte admin et l'« email bombing »
        // d'une victime via l'accusé de réception envoyé à l'adresse saisie.
        RateLimiter::for('public-form', fn (Request $request): Limit => Limit::perMinute(5)->by($request->ip()));
    }

    /**
     * Quand le mode démo est actif, redirige tout e-mail sortant vers le driver
     * « log » pour éviter les envois réels sur les environnements vitrine.
     */
    protected function configureDemoMode(): void
    {
        if ((bool) config('fayeku.demo')) {
            config(['mail.default' => 'log']);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}

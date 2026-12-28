<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60);
        });

        // Webhook Cint Exchange: limite per IP (quello "api" e' unico per tutti i client e
        // chiunque potrebbe esaurirlo facendo ricevere 429 a Cint). Cint invia ogni 25 secondi.
        RateLimiter::for('cint_webhook', function (Request $request) {
            return Limit::perMinute(120)->by('cint_webhook|' . $request->ip());
        });

        // Webhook Respondent Outcomes: contatore separato da Opportunities. Cint invia ogni 15 secondi.
        RateLimiter::for('cint_outcomes_webhook', function (Request $request) {
            return Limit::perMinute(120)->by('cint_outcomes_webhook|' . $request->ip());
        });

        // Ponte dei redirect Cint: un solo client (il server di cint.millebytes.com), un redirect per intervista.
        RateLimiter::for('cint_redirect', function (Request $request) {
            return Limit::perMinute(600)->by('cint_redirect|' . $request->ip());
        });

        // Accesso da start.php: un solo client (il server di cint.millebytes.com), verifica + click per invito.
        RateLimiter::for('cint_start', function (Request $request) {
            return Limit::perMinute(600)->by('cint_start|' . $request->ip());
        });
    }
}

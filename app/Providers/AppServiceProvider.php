<?php

namespace App\Providers;

use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // una sola istanza per richiesta: l'SDL di una ricerca si legge una volta sola
        $this->app->singleton(\App\Services\CiroSurveyService::class);

        // Cint Exchange: costruttori con default espliciti (chiavi lette solo quando servono)
        $this->app->bind(\App\Services\CintExchange\CintOutcomeService::class, function () {
            return new \App\Services\CintExchange\CintOutcomeService();
        });
        $this->app->bind(\App\Services\CintExchange\RedirectBridgeAuthenticator::class, function () {
            return new \App\Services\CintExchange\RedirectBridgeAuthenticator();
        });
        $this->app->bind(\App\Services\CintExchange\CintInviteStartService::class, function () {
            return new \App\Services\CintExchange\CintInviteStartService();
        });
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Webhook Cint Exchange: il body JSON (fino a decine di MB) viene letto grezzo dal
        // controller per verificarne la firma. Questi middleware globali decodificherebbero
        // l'intero JSON prima del controller (memoria x8-x10 del payload) senza alcuna utilita'.
        $isCintWebhook = function ($request) {
            return $request->is('api/cint-exchange/*');
        };
        TrimStrings::skipWhen($isCintWebhook);
        ConvertEmptyStringsToNull::skipWhen($isCintWebhook);
    }
}

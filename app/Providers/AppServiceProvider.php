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
        //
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

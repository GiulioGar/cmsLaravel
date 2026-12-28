<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

// Cint Exchange - webhook Feed Opportunities (gruppo "api": niente sessione/CSRF;
// autenticazione tramite firma X-Lucid-Signature verificata nel controller).
// Raggiungibile SOLO dal ponte pubblico cms_tr/webhook.php (App\Http\CintExchangeBridge):
// dal CMS risponde 404 per qualunque metodo (any: nemmeno un 405 ne rivela l'esistenza; il
// ponte inoltra solo POST). Limite per IP al posto di quello globale "api".
Route::any('/cint-exchange/opportunities', [\App\Http\Controllers\CintExchangeWebhookController::class, 'opportunities'])
    ->withoutMiddleware('throttle:api')
    ->middleware(['cint.bridge', 'throttle:cint_webhook'])
    ->name('cintExchange.webhook.opportunities');

// Cint Exchange - webhook Feed Respondent Outcomes v2: solo dal ponte cms_tr/webhook_outcomes.php
// (App\Http\CintRespondentOutcomeBridge), con chiavi e limite per IP distinti da Opportunities.
Route::any('/cint-exchange/respondent-outcomes', [\App\Http\Controllers\CintRespondentOutcomeWebhookController::class, 'receive'])
    ->withoutMiddleware('throttle:api')
    ->middleware(['cint.bridge', 'throttle:cint_outcomes_webhook'])
    ->name('cintExchange.webhook.respondentOutcomes');

// Cint Exchange - ponte dei redirect: gli script pubblici su cint.millebytes.com inoltrano, server to server
// in POST HTTPS firmato HMAC-SHA256, l'URL originale del redirect (CintExchangeRedirectController).
// Disattivato (404) senza CINT_EXCHANGE_REDIRECT_BRIDGE_KEY; any: anche gli altri metodi ricevono 404.
Route::any('/cint-exchange/redirect', [\App\Http\Controllers\CintExchangeRedirectController::class, 'receive'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:cint_redirect')
    ->name('cintExchange.redirect.bridge');

// Cint Exchange - accesso al sondaggio da start.php (CintExchangeStartController): stessa chiave del ponte,
// firma distinta per l'operazione "start". Disattivato (404) come il ponte dei redirect.
Route::any('/cint-exchange/start', [\App\Http\Controllers\CintExchangeStartController::class, 'receive'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:cint_start')
    ->name('cintExchange.start.bridge');

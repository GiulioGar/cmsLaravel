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

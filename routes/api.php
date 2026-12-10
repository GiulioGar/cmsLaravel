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
// autenticazione tramite firma X-Lucid-Signature verificata nel controller)
Route::post('/cint-exchange/opportunities', [\App\Http\Controllers\CintExchangeWebhookController::class, 'opportunities'])
    ->name('cintExchange.webhook.opportunities');

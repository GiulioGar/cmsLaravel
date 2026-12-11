<?php

namespace App\Http\Middleware;

use App\Http\CintExchangeBridge;
use Closure;
use Illuminate\Http\Request;

/**
 * La rotta del webhook Cint Exchange risponde solo alle richieste arrivate dal ponte
 * cms_tr/webhook.php. Raggiunta attraverso il CMS restituisce 404, come una rotta inesistente.
 */
class CintExchangeBridgeOnly
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->attributes->get(CintExchangeBridge::ATTRIBUTE) !== true) {
            abort(404);
        }

        return $next($request);
    }
}

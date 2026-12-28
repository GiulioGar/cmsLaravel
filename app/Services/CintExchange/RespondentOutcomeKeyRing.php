<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\Log;

/**
 * Chiavi pubbliche del Feed Respondent Outcomes v2: stesso meccanismo di WebhookKeyRing, ma fonte (GET della
 * sottoscrizione Respondent Outcomes), cache, intervallo di aggiornamento e configurazione separati da Opportunities.
 * Una chiave dell'altra sottoscrizione qui non e' valida, a meno che Cint non la restituisca anche per questa.
 */
class RespondentOutcomeKeyRing extends WebhookKeyRing
{
    const CACHE_KEY = 'cint_exchange.respondent_outcomes_keys';
    const LOCK_KEY = 'cint_exchange.respondent_outcomes_keys_refresh';

    public function __construct(callable $fetcher = null)
    {
        parent::__construct(
            $fetcher !== null ? $fetcher : [self::class, 'fetchSubscription'],
            (int) config('cint_exchange.respondent_outcomes.key_refresh_interval', 300),
            (int) config('cint_exchange.respondent_outcomes.key_retention', 90000)
        );
    }

    /** @return array|null risposta della GET autenticata (sola lettura), null se non riuscita */
    public static function fetchSubscription()
    {
        $response = app(CintExchangeClient::class)->getRespondentOutcomesSubscription();
        if ($response->successful()) {
            return $response->json();
        }
        try {
            Log::channel('cint_exchange')->warning('Respondent Outcomes: GET sottoscrizione non riuscita', ['http_status' => $response->status()]);
        } catch (\Throwable $e) {
            // un errore di log non deve interrompere la verifica
        }

        return null;
    }
}

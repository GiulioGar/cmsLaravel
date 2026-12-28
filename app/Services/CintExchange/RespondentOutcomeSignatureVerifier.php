<?php

namespace App\Services\CintExchange;

/**
 * X-Lucid-Signature del Feed Respondent Outcomes v2: stessa verifica di WebhookSignatureVerifier, con le chiavi e le
 * tolleranze di questa sottoscrizione (cint_exchange.respondent_outcomes).
 */
class RespondentOutcomeSignatureVerifier extends WebhookSignatureVerifier
{
    public function __construct(RespondentOutcomeKeyRing $keys)
    {
        parent::__construct(
            $keys,
            (int) config('cint_exchange.respondent_outcomes.timestamp_tolerance', 90000),
            (int) config('cint_exchange.respondent_outcomes.future_skew', 60)
        );
    }
}

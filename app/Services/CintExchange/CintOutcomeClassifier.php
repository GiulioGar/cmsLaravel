<?php

namespace App\Services\CintExchange;

/**
 * Classificazione dell'esito di un redirect Cint Exchange (integrazione Feed = colonna "Standalone").
 *
 * Fonti ufficiali (lette il 17/12/2026):
 * - https://help.cint.com/docs/cint-exchange-response-codes  (marketplace_status = [%InitialStatus%])
 * - https://help.cint.com/docs/client-response-codes-2       (client_status = [%ClientStatus%])
 * - https://help.cint.com/v1/docs/collecting-data-from-redirects
 *
 * Regole:
 * - marketplace_status 3 ("In client survey") = il rispondente e' entrato nella survey del cliente: l'esito
 *   e' dato da client_status. Qualsiasi altro marketplace_status = esito nel pre-screener, e client_status
 *   deve essere -1 ("Never reached client").
 * - ogni codice ha un redirect Standalone (Success, Failure, Over quota, Quality termination, Default) oppure
 *   nessuno (None / N/A / non finale): un redirect ricevuto per un codice senza redirect e' incoerente;
 * - l'endpoint ricevuto deve essere quello su cui l'account manda quel redirect: Success -> complete_it.php,
 *   Over quota -> quotafull_it.php, Failure / Quality termination / Default -> screenout_it.php;
 * - una completa richiede client_status 10 + marketplace_status 3 + complete_it.php: mai il solo endpoint;
 * - codici sconosciuti, combinazioni incoerenti o survey diversa da quella dell'invito: esito sconosciuto,
 *   nessun accredito.
 *
 * Outcome interni (cint_exchange_invites.outcome): 2 = completa e' gia' in uso (CintRewardService,
 * InviteHistoryLoader); 1 screenout, 3 quota piena, 4 terminazione per qualita', 5 altro: confermati il 18/12/2026.
 * Esito sconosciuto = null (da non registrare come esito).
 *
 * Accredito da redirect: credit_authorized resta false finche' lo schema di firma dei redirect non e'
 * confermato (CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED), anche per una completa coerente.
 */
class CintOutcomeClassifier
{
    // categorie
    const COMPLETE = 'complete';
    const SCREENOUT = 'screenout';
    const QUOTA_FULL = 'quota_full';
    const QUALITY_TERMINATION = 'quality_termination';
    const OTHER = 'other';
    const UNKNOWN = 'unknown';

    // outcome interni (numerazione confermata il 18/12/2026)
    const OUTCOME_SCREENOUT = 1;
    const OUTCOME_COMPLETE = 2;
    const OUTCOME_QUOTA_FULL = 3;
    const OUTCOME_QUALITY_TERMINATION = 4;
    const OUTCOME_OTHER = 5;

    const OUTCOMES = [
        self::COMPLETE            => self::OUTCOME_COMPLETE,
        self::SCREENOUT           => self::OUTCOME_SCREENOUT,
        self::QUOTA_FULL          => self::OUTCOME_QUOTA_FULL,
        self::QUALITY_TERMINATION => self::OUTCOME_QUALITY_TERMINATION,
        self::OTHER               => self::OUTCOME_OTHER,
    ];

    // redirect Standalone
    const R_SUCCESS = 'success';
    const R_FAILURE = 'failure';
    const R_OVER_QUOTA = 'over_quota';
    const R_QUALITY = 'quality_termination';
    const R_DEFAULT = 'default';
    const R_NONE = 'none';            // None, N/A, Financial termination: nessuno dei cinque redirect

    /** Redirect Standalone -> endpoint configurato sull'account (redirect predefiniti, 17/12/2026). */
    const ENDPOINT_FOR_REDIRECT = [
        self::R_SUCCESS    => 'complete',
        self::R_OVER_QUOTA => 'quotafull',
        self::R_FAILURE    => 'screenout',
        self::R_QUALITY    => 'screenout',
        self::R_DEFAULT    => 'screenout',
    ];

    const MARKETPLACE_IN_CLIENT_SURVEY = 3;
    const CLIENT_NEVER_REACHED = -1;
    const CLIENT_COMPLETED = 10;

    /**
     * Codici del pre-screener (marketplace_status): [categoria, redirect Standalone].
     * 3 non e' qui: rimanda a client_status.
     */
    const MARKETPLACE_CODES = [
        -1  => [self::UNKNOWN, self::R_NONE],             // Error: failure to load the Marketplace
        1   => [self::UNKNOWN, self::R_NONE],             // In screener (non finale)
        21  => [self::SCREENOUT, self::R_FAILURE],        // Term: industry lockout
        23  => [self::SCREENOUT, self::R_FAILURE],        // Term: standard qualification
        24  => [self::SCREENOUT, self::R_FAILURE],        // Term: custom qualification
        30  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Unique IP
        32  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Invalid traffic
        35  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Supplier PID duplicate
        36  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Cookie duplicate
        37  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // GEO IP mismatch
        40  => [self::QUOTA_FULL, self::R_OVER_QUOTA],    // Quota full
        41  => [self::QUOTA_FULL, self::R_OVER_QUOTA],    // Supplier allocation
        42  => [self::QUOTA_FULL, self::R_OVER_QUOTA],    // Survey closed for entry
        50  => [self::OTHER, self::R_NONE],               // Financial term (redirect "Financial termination")
        98  => [self::OTHER, self::R_NONE],               // End of router (N/A)
        120 => [self::OTHER, self::R_NONE],               // Pre-client survey opt out (N/A)
        122 => [self::OTHER, self::R_NONE],               // Return to Marketplace opt out (N/A)
        123 => [self::OTHER, self::R_NONE],               // Max client survey entries (N/A)
        124 => [self::OTHER, self::R_NONE],               // Max time in router (N/A)
        125 => [self::OTHER, self::R_NONE],               // Max time in router warning opt out (N/A)
        126 => [self::SCREENOUT, self::R_FAILURE],        // Max answer limit
        131 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Supplier encryption failure
        132 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Blocked panelist ID
        133 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Blocked IP
        134 => [self::QUALITY_TERMINATION, self::R_DEFAULT],  // Max completes per day terminate (Standalone: Default)
        138 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Survey group cookie duplicate
        139 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Survey group supplier PID duplicate
        230 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Survey group unique IP
        234 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // OFAC: blocked country IP
        236 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Privacy: no consent
        237 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Privacy: minimum age
        238 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Found on deny list
        240 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Invalid browser
        241 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Respondent threshold limit
        242 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Respondent quality score
        243 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Marketplace signature check
        301 => [self::OTHER, self::R_NONE],               // Voluntary exit
        302 => [self::OTHER, self::R_NONE],               // Duplicate session
        303 => [self::OTHER, self::R_NONE],               // Session timeout
    ];

    /** Codici della survey del cliente (client_status), con marketplace_status 3: [categoria, redirect Standalone]. */
    const CLIENT_CODES = [
        -1  => [self::UNKNOWN, self::R_NONE],             // Never reached client: incoerente con marketplace 3
        1   => [self::UNKNOWN, self::R_NONE],             // In client survey (non finale)
        10  => [self::COMPLETE, self::R_SUCCESS],         // Completed
        11  => [self::COMPLETE, self::R_NONE],            // Adjusted to complete (riconciliazione, nessun redirect)
        20  => [self::SCREENOUT, self::R_FAILURE],        // Term (finale per Standalone)
        26  => [self::QUALITY_TERMINATION, self::R_NONE], // Client post survey terminate
        28  => [self::SCREENOUT, self::R_NONE],           // Post survey termination
        30  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Quality terminate
        33  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Speeder
        34  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Open end terminate
        35  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Encryption failure
        38  => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Post survey quality terminate
        40  => [self::QUOTA_FULL, self::R_OVER_QUOTA],    // Quota full
        60  => [self::OTHER, self::R_NONE],               // Intermediary page rejection by system (N/A)
        62  => [self::OTHER, self::R_NONE],               // Intermediary page rejection by user (N/A)
        66  => [self::OTHER, self::R_NONE],               // Intermediary page rejection by user (N/A)
        70  => [self::OTHER, self::R_SUCCESS],            // Proof complete: redirect Success ma NON una completa
        80  => [self::OTHER, self::R_NONE],               // Proof term
        91  => [self::OTHER, self::R_NONE],               // Redirect failure
        134 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Encryption failure at client survey
        135 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Encryption failure at marketplace return
        136 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Survey closed
        137 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Lack of project specific complete redirect
        233 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Invalid client response status
        235 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Survey requires secure callback
        301 => [self::OTHER, self::R_NONE],               // Voluntary exit
        302 => [self::OTHER, self::R_NONE],               // Duplicate session
        335 => [self::QUALITY_TERMINATION, self::R_QUALITY],  // Server-to-server call failure
    ];

    // motivi
    const W_NOT_VERIFIED = 'redirect_not_verified';
    const W_INVALID_STATUS = 'invalid_status_value';
    const W_UNKNOWN_MARKETPLACE = 'unknown_marketplace_status';
    const W_UNKNOWN_CLIENT = 'unknown_client_status';
    const W_CLIENT_WITHOUT_SURVEY = 'client_status_without_client_survey';
    const W_NO_REDIRECT_EXPECTED = 'no_redirect_expected';
    const W_ENDPOINT_MISMATCH = 'endpoint_mismatch';
    const W_UNKNOWN_ENDPOINT = 'unknown_endpoint';
    const W_SURVEY_MISMATCH = 'survey_mismatch';
    const W_SIGNATURE_UNCONFIRMED = 'signature_scheme_unconfirmed';
    const W_NOT_FINAL = 'status_not_final';

    /** Codici client che il Feed usa per le riconciliazioni (FAQ Cint: la sottoscrizione deve ricevere 26, 28, 38). */
    const FEED_RECONCILIATION_CLIENT_CODES = [11, 26, 28, 38];

    /**
     * Classifica un redirect gia' verificato da CintRedirectVerifier.
     *
     * @param array           $verified         risultato di CintRedirectVerifier::verify()
     * @param string|int|null $expectedSurveyId survey dell'invito: se indicata deve coincidere con survey_id
     */
    public function classifyVerified(array $verified, $expectedSurveyId = null): array
    {
        if (empty($verified['ok']) || !isset($verified['data'], $verified['endpoint'])) {
            return $this->unknown(self::W_NOT_VERIFIED, null, null, null, null);
        }
        $d = $verified['data'];
        $r = $this->classify($verified['endpoint'], $d['marketplace_status'], $d['client_status']);

        if ($expectedSurveyId !== null && (string) $expectedSurveyId !== (string) $d['survey_id']) {
            return $this->unknown(self::W_SURVEY_MISMATCH, $r['source'], $verified['endpoint'], $d['marketplace_status'], $d['client_status']);
        }
        if (($verified['signature_scheme_confirmed'] ?? false) !== true) {
            $r['credit_authorized'] = false;
        }

        return $r;
    }

    /**
     * @param string     $endpoint          complete | screenout | quotafull (CintRedirectVerifier)
     * @param string|int $marketplaceStatus [%InitialStatus%]
     * @param string|int $clientStatus      [%ClientStatus%]
     */
    public function classify(string $endpoint, $marketplaceStatus, $clientStatus): array
    {
        $ms = self::code($marketplaceStatus);
        $cs = self::code($clientStatus);
        if ($ms === null || $cs === null) {
            return $this->unknown(self::W_INVALID_STATUS, null, $endpoint, $marketplaceStatus, $clientStatus);
        }
        if (!in_array($endpoint, self::ENDPOINT_FOR_REDIRECT, true)) {
            return $this->unknown(self::W_UNKNOWN_ENDPOINT, null, $endpoint, $ms, $cs);
        }

        if ($ms === self::MARKETPLACE_IN_CLIENT_SURVEY) {
            $source = 'client';
            if (!isset(self::CLIENT_CODES[$cs])) {
                return $this->unknown(self::W_UNKNOWN_CLIENT, $source, $endpoint, $ms, $cs);
            }
            list($category, $redirect) = self::CLIENT_CODES[$cs];
        } else {
            $source = 'marketplace';
            if (!isset(self::MARKETPLACE_CODES[$ms])) {
                return $this->unknown(self::W_UNKNOWN_MARKETPLACE, $source, $endpoint, $ms, $cs);
            }
            if ($cs !== self::CLIENT_NEVER_REACHED) {
                return $this->unknown(self::W_CLIENT_WITHOUT_SURVEY, $source, $endpoint, $ms, $cs);
            }
            list($category, $redirect) = self::MARKETPLACE_CODES[$ms];
        }

        if ($category === self::UNKNOWN || $redirect === self::R_NONE) {
            // codice non finale o senza redirect Standalone: un redirect ricevuto non e' spiegabile
            return $this->unknown(self::W_NO_REDIRECT_EXPECTED, $source, $endpoint, $ms, $cs);
        }
        if (self::ENDPOINT_FOR_REDIRECT[$redirect] !== $endpoint) {
            return $this->unknown(self::W_ENDPOINT_MISMATCH, $source, $endpoint, $ms, $cs);
        }

        $eligible = $category === self::COMPLETE
            && $ms === self::MARKETPLACE_IN_CLIENT_SURVEY && $cs === self::CLIENT_COMPLETED && $endpoint === 'complete';

        return [
            'category'          => $category,
            'outcome'           => self::OUTCOMES[$category],
            'consistent'        => true,
            'reason'            => $eligible && !CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED ? self::W_SIGNATURE_UNCONFIRMED : null,
            'source'            => $source,
            'standalone'        => $redirect,
            'endpoint'          => $endpoint,
            'marketplace_status' => $ms,
            'client_status'     => $cs,
            'credit_eligible'   => $eligible,
            'credit_authorized' => $eligible && CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED,
        ];
    }

    /**
     * Classificazione dai soli codici di stato, senza redirect (Feed Respondent Outcomes v2). Stesse tabelle di
     * classify(); in piu':
     * - final = false per i codici non finali (1 "In screener", client 1 "In client survey"): sessione in corso;
     * - completa = marketplace 3 con client 10 (Completed) o 11 (Adjusted to complete, riconciliazione positiva);
     * - reconciliation_code = client 11 / 26 / 28 / 38 (codici di riconciliazione del Feed, FAQ Cint).
     * credit_authorized sempre false: dal Feed non parte nessun accredito automatico.
     *
     * @param string|int $marketplaceStatus
     * @param string|int $clientStatus
     */
    public function classifyStatus($marketplaceStatus, $clientStatus): array
    {
        $ms = self::code($marketplaceStatus);
        $cs = self::code($clientStatus);
        $out = ['category' => self::UNKNOWN, 'outcome' => null, 'final' => false, 'reason' => null, 'source' => null,
            'marketplace_status' => $ms, 'client_status' => $cs, 'reconciliation_code' => false,
            'credit_eligible' => false, 'credit_authorized' => false];
        if ($ms === null || $cs === null) {
            return ['reason' => self::W_INVALID_STATUS, 'marketplace_status' => $marketplaceStatus, 'client_status' => $clientStatus] + $out;
        }
        if ($ms === self::MARKETPLACE_IN_CLIENT_SURVEY) {
            $out['source'] = 'client';
            if (!isset(self::CLIENT_CODES[$cs])) {
                return ['reason' => self::W_UNKNOWN_CLIENT] + $out;
            }
            $category = self::CLIENT_CODES[$cs][0];
            $out['reconciliation_code'] = in_array($cs, self::FEED_RECONCILIATION_CLIENT_CODES, true);
            if ($cs === self::CLIENT_NEVER_REACHED) {
                return ['reason' => self::W_INVALID_STATUS] + $out;
            }
        } else {
            $out['source'] = 'marketplace';
            if (!isset(self::MARKETPLACE_CODES[$ms])) {
                return ['reason' => self::W_UNKNOWN_MARKETPLACE] + $out;
            }
            if ($cs !== self::CLIENT_NEVER_REACHED) {
                return ['reason' => self::W_CLIENT_WITHOUT_SURVEY] + $out;
            }
            $category = self::MARKETPLACE_CODES[$ms][0];
        }
        if ($category === self::UNKNOWN) {
            return ['reason' => self::W_NOT_FINAL] + $out;   // -1, 1 (screener), client 1: in corso o errore di caricamento
        }

        return ['category' => $category, 'outcome' => self::OUTCOMES[$category], 'final' => true,
            'credit_eligible' => $category === self::COMPLETE] + $out;
    }

    /** Codice di stato come intero: cifre senza zeri iniziali oppure -1; null altrimenti. */
    private static function code($value)
    {
        if (is_int($value)) {
            return $value >= -1 && $value <= 999999 ? $value : null;
        }
        if (is_string($value) && preg_match('/^(-1|0|[1-9][0-9]{0,5})\z/', $value)) {
            return (int) $value;
        }

        return null;
    }

    private function unknown(string $reason, $source, $endpoint, $ms, $cs): array
    {
        return [
            'category'           => self::UNKNOWN,
            'outcome'            => null,
            'consistent'         => false,
            'reason'             => $reason,
            'source'             => $source,
            'standalone'         => null,
            'endpoint'           => $endpoint,
            'marketplace_status' => $ms,
            'client_status'      => $cs,
            'credit_eligible'    => false,
            'credit_authorized'  => false,
        ];
    }
}

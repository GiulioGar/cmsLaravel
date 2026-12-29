<?php

namespace App\Console\Commands;

use App\Services\CintExchange\CintExchangeClient;
use App\Services\CintExchange\RespondentOutcomeKeyRing;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Sottoscrizione Respondent Outcomes v2 di Cint Exchange: SOLO uso manuale, separata da Opportunities
 * (cint-exchange:subscription), che non viene mai letta ne' modificata.
 *
 *   payload  body che verrebbe inviato (nessuna chiamata)
 *   show     GET della sottoscrizione (sola lettura, nessuna cache toccata)
 *   create   GET, poi POST SOLO se Cint dichiara che non ne esiste una, poi GET di controllo. Richiede --confirm
 *
 * Cint ammette una sola sottoscrizione per Supplier Code e la POST SOSTITUISCE quella esistente, senza avvisare:
 * per questo create si ferma se ne trova una e anche se la risposta della GET non e' riconosciuta. In assenza di
 * sottoscrizione Cint risponde 404 "suppliercode not found" (confermato da Cint per email il 10/12/2026).
 * Nessuna opzione forza la sostituzione e nessuna azione elimina.
 */
class CintExchangeOutcomesSubscription extends Command
{
    const EXISTS = 'exists';
    const ABSENT = 'absent';
    const UNKNOWN = 'unknown';

    /** Script pubblico del ponte Respondent Outcomes: un altro indirizzo (es. webhook.php) e' un errore. */
    const BRIDGE_SCRIPT = 'webhook_outcomes.php';

    protected $signature = 'cint-exchange:outcomes-subscription
        {action=show : payload | show | create}
        {--confirm : obbligatorio per create}';

    protected $description = 'Sottoscrizione Respondent Outcomes v2 Cint Exchange (solo uso manuale, non sostituisce quella esistente)';

    public function handle(CintExchangeClient $client)
    {
        $action = strtolower((string) $this->argument('action'));
        if (!in_array($action, ['payload', 'show', 'create'], true)) {
            $this->error('Azione non valida: usare payload, show o create.');

            return 1;
        }

        $body = null;
        if ($action !== 'show') {
            $callback = $this->callbackUrl();
            if ($callback === null) {
                return 1;
            }
            $body = $client->respondentOutcomesSubscriptionBody($callback);
        }
        if ($action === 'payload') {
            $this->line($this->pretty($body));

            return 0;
        }

        $missing = $client->missingSettings();
        if (blank(config('cint_exchange.supplier_code'))) {
            $missing[] = 'CINT_EXCHANGE_SUPPLIER_CODE';
        }
        if ($missing) {
            $this->error('Configurazione incompleta nel file .env: ' . implode(', ', $missing));

            return 1;
        }

        if ($action === 'show') {
            return $this->show($client);
        }
        if (!$this->option('confirm')) {
            $this->error('create attiva la sottoscrizione reale su Cint: ripetere con --confirm. Nessuna chiamata eseguita.');

            return 1;
        }

        return $this->create($client, $body);
    }

    private function show(CintExchangeClient $client)
    {
        $response = $this->read($client);
        if ($response === null) {
            return 1;
        }
        $this->printResponse('GET sottoscrizione Respondent Outcomes', $response);
        switch (self::state($response)) {
            case self::EXISTS:
                $this->info('Sottoscrizione presente.');
                $this->printKeys($response);

                return 0;
            case self::ABSENT:
                $this->info('Nessuna sottoscrizione presente.');

                return 0;
            default:
                $this->error('Risposta non riconosciuta: non si può stabilire se una sottoscrizione esiste.');

                return 1;
        }
    }

    private function create(CintExchangeClient $client, array $body)
    {
        $before = $this->read($client);
        if ($before === null) {
            $this->error('Nessuna POST inviata.');

            return 1;
        }
        $state = self::state($before);
        if ($state !== self::ABSENT) {
            $this->printResponse('GET sottoscrizione Respondent Outcomes', $before);
        }
        if ($state === self::EXISTS) {
            if (self::matches($before, $body)) {
                $this->info('La sottoscrizione richiesta è già attiva: nessuna modifica.');

                return 0;
            }
            $this->error('Esiste già una sottoscrizione diversa: NON viene sostituita, nessuna POST inviata. Conservare la risposta e verificare chi la usa.');

            return 1;
        }
        if ($state !== self::ABSENT) {
            $this->error('Non si può escludere che una sottoscrizione esista già: nessuna POST inviata.');

            return 1;
        }

        $this->line('Nessuna sottoscrizione presente. Body della POST:');
        $this->line($this->pretty($body));
        try {
            $response = $client->createRespondentOutcomesSubscription($body);
        } catch (ConnectionException $e) {
            $this->error('Connessione interrotta durante la POST: la sottoscrizione potrebbe essere stata creata. Controllare con show prima di ripetere.');

            return 1;
        }
        $this->printResponse('POST sottoscrizione Respondent Outcomes', $response);
        if (!$response->successful()) {
            $this->error('Cint non ha accettato la richiesta. Controllare con show prima di ripetere.');

            return 1;
        }

        $after = $this->read($client);
        if ($after === null || self::state($after) !== self::EXISTS || !self::matches($after, $body)) {
            if ($after !== null) {
                $this->printResponse('GET di controllo', $after);
            }
            $this->error('POST accettata, ma la rilettura non conferma indirizzo e filtro richiesti. Controllare con show.');

            return 1;
        }
        $this->info('Sottoscrizione creata e verificata: indirizzo e filtro corrispondono.');
        $this->printKeys($after);

        return 0;
    }

    /** GET della sottoscrizione; null (con messaggio) se Cint non e' raggiungibile. */
    private function read(CintExchangeClient $client)
    {
        try {
            return $client->getRespondentOutcomesSubscription();
        } catch (ConnectionException $e) {
            $this->error('API Cint non raggiungibili (timeout, rete o certificato SSL): stato della sottoscrizione non letto.');

            return null;
        }
    }

    /**
     * Assente solo con HTTP 404 o con un JSON esplicitamente vuoto (null, {}, []); presente solo se c'e' un callback.
     * Tutto il resto (altri errori, corpo vuoto, HTML, JSON inatteso) e' "sconosciuto".
     */
    private static function state(Response $response): string
    {
        if ($response->status() === 404) {
            return self::ABSENT;
        }
        if ($response->status() !== 200) {
            return self::UNKNOWN;
        }
        $json = json_decode($response->body(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return self::UNKNOWN;
        }
        if ($json === null || $json === []) {
            return self::ABSENT;
        }

        return is_array($json) && isset($json['callback']) && is_string($json['callback']) && $json['callback'] !== '' ? self::EXISTS : self::UNKNOWN;
    }

    /** Stesso indirizzo e stesso filtro (decodifica a oggetti: {} e [] sono diversi). */
    private static function matches(Response $response, array $body): bool
    {
        $current = json_decode($response->body());

        return is_object($current) && isset($current->callback, $current->outcomes) && $current->callback === $body['callback']
            && json_encode($current->outcomes) === json_encode($body['outcomes']);
    }

    private function callbackUrl()
    {
        // solo l'indirizzo pubblico del ponte: a Cint non va mai comunicato un indirizzo del CMS
        $url = trim((string) config('cint_exchange.respondent_outcomes.callback_url'));
        if ($url === '') {
            $this->error('Impostare CINT_EXCHANGE_OUTCOMES_CALLBACK_URL (es. https://stats.primisoft.com/cms_tr/' . self::BRIDGE_SCRIPT . ').');

            return null;
        }
        $p = parse_url($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !is_array($p) || ($p['scheme'] ?? '') !== 'https'
            || isset($p['user']) || isset($p['query']) || isset($p['fragment'])) {
            $this->error('URL del webhook non valido: serve un indirizzo HTTPS senza credenziali né parametri.');

            return null;
        }
        $appUrl = rtrim((string) config('app.url'), '/');
        if (($appUrl !== '' && stripos($url, $appUrl . '/') === 0) || stripos($url, '/api/cint-exchange') !== false) {
            $this->error('L\'URL punta al CMS: usare l\'indirizzo del ponte pubblico cms_tr/' . self::BRIDGE_SCRIPT . '.');

            return null;
        }
        if (basename((string) ($p['path'] ?? '')) !== self::BRIDGE_SCRIPT) {
            $this->error('L\'URL deve terminare con ' . self::BRIDGE_SCRIPT . ': gli altri indirizzi non ricevono Respondent Outcomes.');

            return null;
        }

        return $url;
    }

    private function printKeys(Response $response)
    {
        $json = $response->json();
        $count = is_array($json) ? count(RespondentOutcomeKeyRing::extractKeys($json)) : 0;
        $this->line('Chiavi pubbliche riconosciute nella risposta: ' . $count . '.');
        if ($count === 0) {
            $this->warn('Senza chiave pubblica il webhook rifiuta i messaggi, e dopo 24 ore di rifiuti Cint cancella la sottoscrizione.');
        }
    }

    private function printResponse(string $label, Response $response)
    {
        $this->line($label . ': HTTP ' . $response->status());
        $json = json_decode($response->body());
        $this->line(is_object($json) || is_array($json) ? $this->pretty($json) : $response->body());
    }

    private function pretty($data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

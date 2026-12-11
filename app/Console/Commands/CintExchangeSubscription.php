<?php

namespace App\Console\Commands;

use App\Services\CintExchange\CintExchangeClient;
use App\Services\CintExchange\WebhookKeyRing;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;

/**
 * Sottoscrizione Feed Opportunities di Cint Exchange: SOLO uso manuale, nessuna esecuzione
 * automatica. create e delete richiedono --confirm.
 *
 *   payload  body che verrebbe inviato (nessuna chiamata)
 *   show     GET della sottoscrizione: risposta grezza (sola lettura, cache non toccata)
 *   keys     GET della sottoscrizione e aggiornamento delle chiavi in cache
 *   create   POST (crea o SOSTITUISCE la sottoscrizione del supplier code) + chiavi in cache
 *   delete   DELETE: Cint smette di inviare opportunita'
 *
 * La risposta e' stampata grezza perche' la sua struttura non e' documentata: va verificata
 * al primo test reale. Non contiene la API key (che viaggia solo nell'header).
 */
class CintExchangeSubscription extends Command
{
    protected $signature = 'cint-exchange:subscription
        {action=show : payload | show | keys | create | delete}
        {--confirm : obbligatorio per create e delete}';

    protected $description = 'Sottoscrizione Feed Opportunities Cint Exchange (solo uso manuale)';

    public function handle(CintExchangeClient $client, WebhookKeyRing $keys)
    {
        $action = strtolower((string) $this->argument('action'));
        if (!in_array($action, ['payload', 'show', 'keys', 'create', 'delete'], true)) {
            $this->error('Azione non valida: usare payload, show, keys, create o delete.');

            return 1;
        }

        if ($action === 'payload') {
            return $this->payload($client);
        }

        $missing = $client->missingSettings();
        if (blank(config('cint_exchange.supplier_code'))) {
            $missing[] = 'CINT_EXCHANGE_SUPPLIER_CODE';
        }
        if ($missing) {
            $this->error('Configurazione incompleta nel file .env: ' . implode(', ', $missing));

            return 1;
        }

        if (in_array($action, ['create', 'delete'], true) && !$this->option('confirm')) {
            $this->error("'$action' modifica la sottoscrizione reale su Cint: ripetere con --confirm.");

            return 1;
        }

        try {
            return $this->{$action}($client, $keys);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $this->error('API Cint non raggiungibili (timeout, rete o certificato SSL).');

            return 1;
        }
    }

    private function payload(CintExchangeClient $client)
    {
        $callback = $this->callbackUrl();
        if ($callback === null) {
            return 1;
        }
        $this->line($this->pretty($client->opportunitiesSubscriptionBody($callback)));

        return 0;
    }

    private function show(CintExchangeClient $client)
    {
        $response = $client->getOpportunitiesSubscription();
        $this->printResponse('GET sottoscrizione', $response);

        if ($response->successful() && is_array($response->json())) {
            $found = WebhookKeyRing::extractKeys($response->json());
            $this->line('Chiavi pubbliche EC riconosciute nella risposta: ' . count($found) . $this->fingerprints(array_keys($found)));
        }

        return $response->successful() ? 0 : 1;
    }

    private function keys(CintExchangeClient $client, WebhookKeyRing $keys)
    {
        $result = $keys->refresh(true);
        $this->line('Aggiornamento chiavi: ' . $result['status'] . ' (trovate ' . $result['found'] . ', in cache ' . $result['count'] . ')');
        foreach ($keys->summary() as $fingerprint => $lastSeen) {
            $this->line('  ' . $fingerprint . '  ultima conferma da Cint: ' . ($lastSeen ? date('Y-m-d H:i:s', $lastSeen) : '-'));
        }

        return $result['status'] === WebhookKeyRing::REFRESHED ? 0 : 1;
    }

    private function create(CintExchangeClient $client, WebhookKeyRing $keys)
    {
        $callback = $this->callbackUrl();
        if ($callback === null) {
            return 1;
        }

        $body = $client->opportunitiesSubscriptionBody($callback);
        $this->warn('POST crea o SOSTITUISCE la sottoscrizione Opportunities di questo supplier code.');
        $this->line($this->pretty($body));

        $response = $client->createOpportunitiesSubscription($body);
        $this->printResponse('POST sottoscrizione', $response);
        if (!$response->successful()) {
            return 1;
        }

        // la doc dice che anche la risposta di creazione contiene i campi di sicurezza
        $json = $response->json();
        if (is_array($json)) {
            $fromPost = new WebhookKeyRing(function () use ($json) {
                return $json;
            });
            $this->line('Chiavi dalla risposta POST: ' . $fromPost->refresh(true)['status']);
        }

        return $this->keys($client, $keys);
    }

    private function delete(CintExchangeClient $client)
    {
        $response = $client->deleteOpportunitiesSubscription();
        $this->printResponse('DELETE sottoscrizione', $response);

        return $response->successful() ? 0 : 1;
    }

    private function callbackUrl()
    {
        // Solo l'URL esplicito del ponte pubblico (cms_tr/webhook.php): a Cint non va mai
        // comunicato un indirizzo del CMS, quindi nessun default ricavato da APP_URL o dalle rotte.
        $url = trim((string) config('cint_exchange.webhook.callback_url'));
        if ($url === '') {
            $this->error('Impostare CINT_EXCHANGE_CALLBACK_URL (es. https://stats.primisoft.com/cms_tr/webhook.php).');

            return null;
        }

        if (strpos($url, 'https://') !== 0 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            $this->error('URL del webhook non valido o non HTTPS: ' . $url);

            return null;
        }

        $appUrl = rtrim((string) config('app.url'), '/');
        if (($appUrl !== '' && stripos($url, $appUrl . '/') === 0) || stripos($url, '/api/cint-exchange') !== false) {
            $this->error('L\'URL punta al CMS: usare l\'indirizzo del ponte pubblico cms_tr/webhook.php.');

            return null;
        }

        return $url;
    }

    private function printResponse(string $label, Response $response)
    {
        $this->line($label . ': HTTP ' . $response->status());
        $json = $response->json();
        $this->line(is_array($json) ? $this->pretty($json) : $response->body());
    }

    private function fingerprints(array $fingerprints): string
    {
        if (!$fingerprints) {
            return '';
        }

        return ' (' . implode(', ', array_map(function ($fp) {
            return substr($fp, 0, 16);
        }, $fingerprints)) . ')';
    }

    private function pretty(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

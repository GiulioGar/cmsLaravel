<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Traduzione delle qualificazioni Cint (question_id + precode) tramite le API Lookup:
 *  - Lookup/v1/QuestionLibrary/AllQuestions/{cl}                 (una chiamata per tutte le domande)
 *  - Lookup/v1/QuestionLibrary/AllQuestionOptions/{cl}/{question} (una chiamata per domanda)
 *
 * Ogni risposta resta in cache 7 giorni; un errore viene ricordato per 10 minuti, cosi' una API
 * non raggiungibile non viene interrogata a ogni apertura di pagina. In una singola richiesta HTTP
 * si fanno al massimo MAX_FRESH_CALLS chiamate nuove ed entro FRESH_BUDGET_SECONDS: il resto
 * viene mostrato come codice e tradotto alle aperture successive.
 * Una domanda o un precode non riconosciuti non vengono mai "indovinati": restano il codice.
 */
class QualificationLookup
{
    const TTL = 604800;
    const FAIL_TTL = 600;
    const MAX_FRESH_CALLS = 12;
    const FRESH_BUDGET_SECONDS = 20;
    const CACHE_PREFIX = 'cint_exchange.lookup.';

    /** @var CintExchangeClient */
    private $client;

    /** @var int */
    private $countryLanguageId;

    /** @var int */
    private $freshCalls = 0;

    /** @var float|null */
    private $firstCallAt;

    /** @var array memo per richiesta */
    private $memo = [];

    public function __construct(CintExchangeClient $client = null, int $countryLanguageId = null)
    {
        $config = (array) config('cint_exchange');
        // chiamate di sola lettura: timeout piu' brevi del default, la pagina non deve restare appesa
        $this->client = $client ?: new CintExchangeClient(array_merge($config, ['timeout' => 6, 'connect_timeout' => 3]));
        $this->countryLanguageId = $countryLanguageId ?: (int) ($config['country_language_id'] ?? 13);
    }

    /**
     * Domande standard del mercato: [question_id => ['name', 'text', 'type']].
     */
    public function questions(): array
    {
        return $this->remember('questions.' . $this->countryLanguageId, function () {
            $json = $this->get('Lookup/v1/QuestionLibrary/AllQuestions/' . $this->countryLanguageId);
            $map = [];
            foreach ((array) ($json['Questions'] ?? []) as $q) {
                if (!is_array($q) || !isset($q['QuestionID']) || !is_numeric($q['QuestionID'])) {
                    continue;
                }
                $map[(int) $q['QuestionID']] = [
                    'name' => isset($q['Name']) && is_scalar($q['Name']) ? (string) $q['Name'] : null,
                    'text' => isset($q['QuestionText']) && is_scalar($q['QuestionText']) ? (string) $q['QuestionText'] : null,
                    'type' => isset($q['QuestionType']) && is_scalar($q['QuestionType']) ? (string) $q['QuestionType'] : null,
                ];
            }

            return $map;
        });
    }

    /** @return array|null name/text/type, null se la domanda non e' nella libreria standard */
    public function question(int $questionId)
    {
        $all = $this->questions();

        return isset($all[$questionId]) ? $all[$questionId] : null;
    }

    /**
     * Opzioni di una domanda: [precode => testo].
     */
    public function options(int $questionId): array
    {
        return $this->remember('options.' . $this->countryLanguageId . '.' . $questionId, function () use ($questionId) {
            $json = $this->get('Lookup/v1/QuestionLibrary/AllQuestionOptions/' . $this->countryLanguageId . '/' . $questionId);
            $map = [];
            foreach ((array) ($json['QuestionOptions'] ?? []) as $o) {
                if (!is_array($o) || !isset($o['Precode']) || !is_scalar($o['Precode'])) {
                    continue;
                }
                $text = isset($o['OptionText']) && is_scalar($o['OptionText']) ? trim((string) $o['OptionText']) : '';
                if ($text !== '') {
                    $map[(string) $o['Precode']] = $text;
                }
            }

            return $map;
        });
    }

    /** true se la traduzione non e' possibile (API non configurate): si mostrano solo i codici */
    public function isAvailable(): bool
    {
        return $this->client->isConfigured();
    }

    private function remember(string $key, callable $fetch): array
    {
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        $cached = Cache::get(self::CACHE_PREFIX . $key);
        if (is_array($cached) && array_key_exists('v', $cached) && is_array($cached['v'])) {
            return $this->memo[$key] = $cached['v'];
        }

        if (!$this->canCallApi()) {
            return []; // nessuna memo: una richiesta successiva potra' ancora tradurre
        }

        $this->freshCalls++;
        if ($this->firstCallAt === null) {
            $this->firstCallAt = microtime(true);
        }

        try {
            $value = $fetch();
            Cache::put(self::CACHE_PREFIX . $key, ['v' => $value], self::TTL);
        } catch (\Throwable $e) {
            // mai il messaggio grezzo: puo' contenere l'URL; la chiave API non compare comunque
            Log::warning('Cint Exchange: lookup qualificazioni non riuscito', ['lookup' => $key, 'error' => get_class($e)]);
            $value = [];
            Cache::put(self::CACHE_PREFIX . $key, ['v' => $value], self::FAIL_TTL);
        }

        return $this->memo[$key] = $value;
    }

    private function canCallApi(): bool
    {
        if (!$this->client->isConfigured() || $this->freshCalls >= self::MAX_FRESH_CALLS) {
            return false;
        }

        return $this->firstCallAt === null || (microtime(true) - $this->firstCallAt) < self::FRESH_BUDGET_SECONDS;
    }

    /** @throws \RuntimeException se la risposta non e' valida */
    private function get(string $path): array
    {
        $response = $this->client->request('GET', $path);
        if (!$response->successful()) {
            throw new \RuntimeException('HTTP ' . $response->status());
        }
        $json = $response->json();
        if (!is_array($json) || (isset($json['ApiResult']) && (int) $json['ApiResult'] !== 0)) {
            throw new \RuntimeException('Risposta Lookup non valida');
        }

        return $json;
    }
}

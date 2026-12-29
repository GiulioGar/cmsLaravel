<?php

namespace App\Services\CintExchange;

/**
 * Firma degli Entry Link Cint Exchange. Documentazione ufficiale: https://help.cint.com/docs/fr/sha-1-hashing
 * (esempi verificati in tests/Unit/CintSha1OfficialExampleTest.php); strumento: https://hash.lucidhq.engineering/.
 *
 * - messaggio: l'intero URL in UTF-8, compreso il carattere & finale (aggiunto se manca);
 * - HMAC-SHA1 con la Hash Key (CINT_EXCHANGE_HASH_KEY -> config cint_exchange.hash_key);
 * - Base64 URL-safe senza padding: + diventa -, / diventa _, = rimosso;
 * - il risultato va in coda come ultimo parametro: URL&hash=<firma>.
 *
 * La Hash Key resta solo nella proprieta' privata: non e' mai argomento di un metodo (non compare
 * negli stack trace), non entra nei messaggi delle eccezioni e __debugInfo la nasconde a var_dump/dump.
 * I messaggi delle eccezioni non riportano nemmeno l'URL, che puo' contenere dati dell'iscritto.
 */
class CintEntryLinkSigner
{
    const HASH_PARAM = 'hash';

    /** Lunghezza massima dell'URL firmato, in byte (limite prudenziale dei browser). */
    const MAX_URL_LENGTH = 2048;

    /** Lunghezza della firma: 20 byte di SHA-1 in Base64 senza padding. */
    const HASH_LENGTH = 27;

    /** @var string */
    private $key;

    /**
     * @param string|null $hashKey null = config('cint_exchange.hash_key')
     * @throws \RuntimeException chiave mancante
     */
    public function __construct(string $hashKey = null)
    {
        $key = $hashKey !== null ? $hashKey : config('cint_exchange.hash_key');
        if (!is_string($key) || trim($key) === '') {
            throw new \RuntimeException('Hash Key Cint non configurata (CINT_EXCHANGE_HASH_KEY).');
        }
        $this->key = $key;
    }

    /**
     * Restituisce l'URL firmato: URL (con & finale) seguito da hash=<firma>.
     *
     * @throws \InvalidArgumentException URL non valido, gia' firmato o troppo lungo
     */
    public function sign(string $url): string
    {
        $message = $this->message($url);
        $signed = $message . self::HASH_PARAM . '=' . $this->hash($message);

        if (strlen($signed) > self::MAX_URL_LENGTH) {
            throw new \InvalidArgumentException('URL troppo lungo: firmato supererebbe ' . self::MAX_URL_LENGTH . ' caratteri.');
        }

        return $signed;
    }

    /**
     * Firma di un messaggio gia' pronto (URL completo con & finale), senza validazione dell'URL.
     * Serve ai controlli puntuali; per gli Entry Link usare sign().
     */
    public function hash(string $message): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha1', $message, $this->key, true)), '+/', '-_'), '=');
    }

    /** Nasconde la chiave a var_dump(), dump() e dd(). */
    public function __debugInfo()
    {
        return ['key' => '***'];
    }

    /**
     * URL validato e completato con & finale: e' il messaggio da firmare.
     *
     * @throws \InvalidArgumentException
     */
    private function message(string $url): string
    {
        if ($url === '' || !preg_match('//u', $url)) {
            throw new \InvalidArgumentException('URL non valido: vuoto o non in UTF-8.');
        }
        // niente spazi, a capo o caratteri di controllo (anche Unicode)
        if (preg_match('/[\s\p{Z}\p{C}]/u', $url)) {
            throw new \InvalidArgumentException('URL non valido: contiene spazi o caratteri di controllo.');
        }
        if (strlen($url) > self::MAX_URL_LENGTH) {
            throw new \InvalidArgumentException('URL troppo lungo: oltre ' . self::MAX_URL_LENGTH . ' caratteri.');
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || strtolower($parts['scheme']) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('URL non valido: serve un indirizzo https assoluto.');
        }
        if (isset($parts['fragment']) || strpos($url, '#') !== false) {
            throw new \InvalidArgumentException('URL non valido: il frammento (#) non e\' ammesso.');
        }
        if (!isset($parts['query']) || $parts['query'] === '') {
            throw new \InvalidArgumentException('URL non valido: mancano i parametri.');
        }

        $query = $parts['query'];
        if (substr($query, -1) === '&') {
            $query = substr($query, 0, -1);
        }
        foreach (explode('&', $query) as $pair) {
            $name = explode('=', $pair, 2)[0];
            if ($name === '') {
                throw new \InvalidArgumentException('URL non valido: parametro vuoto.');
            }
            if (strcasecmp(rawurldecode($name), self::HASH_PARAM) === 0) {
                throw new \InvalidArgumentException('URL gia\' firmato: contiene il parametro hash.');
            }
        }

        return substr($url, -1) === '&' ? $url : $url . '&';
    }
}

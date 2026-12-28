<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Esportazione CSV / Copia di un campione Cint Exchange (stesso contenuto per entrambi i pulsanti).
 *
 * Formato di Gestione Campioni (CampionamentoController) con la colonna "link" in coda:
 *   uid;email;firstName;genderSuffix;sid;prj;argo;bytes;loi;token;link
 *   sid = survey Cint, prj = "CX" + survey, argo = testo generico (il nome Cint puo' contenere dati del cliente),
 *   bytes = incentivo memorizzato nel campione (cint_sample_batch_surveys, mai ricalcolato),
 *   loi = durata memorizzata nel campione (minuti, per eccesso), token = t_user_info.token,
 *   link = link individuale di start.php (CintInviteAccessLink::urlsFor, stabile tra esportazioni).
 *
 * Prima di produrre qualsiasi riga, per ogni survey distinta del campione:
 *   - CintEntryLinkService::ensureLink(): legge il Supplier Link e lo crea SOLO se assente (redirect dell'account);
 *   - i cinque redirect devono essere quelli gia' configurati su cint.millebytes.com (vedi redirectProblems());
 *     non vengono mai modificati.
 * Un qualsiasi problema (Supplier Link, redirect, incentivo, iscritti, link) blocca l'esportazione intera:
 * nessun CSV parziale e nessun cambio di stato.
 *
 * Scritture: solo il campione (stato 1 -> 2, exported_at, export_count), con UPDATE condizionato sullo stato.
 * Nessuna email, nessun sent_at: gli inviti restano non inviati finche' l'operatore non conferma l'invio
 * (CintSampleBatchService::confirmSent), e start.php li rifiuta come non validi fino ad allora (oltre al blocco della firma dei redirect).
 */
class CintSampleExportService
{
    const HEADER = ['uid', 'email', 'firstName', 'genderSuffix', 'sid', 'prj', 'argo', 'bytes', 'loi', 'token', 'link'];
    const PRJ_PREFIX = 'CX';
    const ARGO = 'Sondaggio di opinione';

    /** Script di ritorno attesi per ciascun redirect del Supplier Link. */
    const REDIRECT_PATHS = [
        'SuccessLink'            => '/complete_it.php',
        'OverQuotaLink'          => '/quotafull_it.php',
        'FailureLink'            => '/screenout_it.php',
        'QualityTerminationLink' => '/screenout_it.php',
        'DefaultLink'            => '/screenout_it.php',
    ];

    /**
     * Parametri che CintRedirectVerifier richiede, con i segnaposto configurati sull'account (verificati il 17/12/2026);
     * survey_id accetta anche [%TSFN%] (indicato dalla documentazione attuale).
     */
    const REDIRECT_PARAMS = [
        'pid'                => ['[%PID%]'],
        'mid'                => ['[%MID%]'],
        'survey_id'          => ['[%RSFN%]', '[%TSFN%]'],
        'marketplace_status' => ['[%InitialStatus%]'],
        'client_status'      => ['[%ClientStatus%]'],
    ];

    const REDIRECT_LABELS = [
        'SuccessLink'            => 'completa',
        'OverQuotaLink'          => 'quota piena',
        'FailureLink'            => 'screenout',
        'QualityTerminationLink' => 'terminazione per qualità',
        'DefaultLink'            => 'predefinito',
    ];

    /** @var CintSampleBatchService */
    private $batches;
    /** @var CintInviteAccessLink */
    private $links;
    /** @var CintEntryLinkService|null */
    private $entryLinks;

    public function __construct(CintSampleBatchService $batches = null, CintInviteAccessLink $links = null, CintEntryLinkService $entryLinks = null)
    {
        $this->batches = $batches ?: new CintSampleBatchService();
        $this->links = $links ?: new CintInviteAccessLink();
        $this->entryLinks = $entryLinks;
    }

    /**
     * @return array status: exported (csv_text, filename, rows, surveys, batch) | not_found | error (message)
     */
    public function export(int $batchId): array
    {
        if (!CintSampleBatchService::tablesExist()) {
            return $this->error('Le tabelle dei campioni non esistono.');
        }
        $this->batches->cleanupExpired();

        $batch = DB::table('cint_sample_batches')->where('id', $batchId)->first();
        if (!$batch) {
            return ['status' => 'not_found', 'message' => 'Campione non trovato.'];
        }
        if (!in_array((int) $batch->status, [CintSampleBatchService::PREPARED, CintSampleBatchService::EXPORTED], true)) {
            return $this->error('Il campione è ' . mb_strtolower(CintSampleBatchService::STATUS_LABELS[(int) $batch->status] ?? 'chiuso')
                . ': non può essere esportato.');
        }

        // inviti e anagrafica (una query), in ordine stabile
        $invites = DB::table('cint_exchange_invites as i')
            ->leftJoin('t_user_info as u', 'u.user_id', '=', 'i.user_id')
            ->where('i.batch_id', $batchId)
            ->orderBy('i.survey_id')->orderBy('i.id')
            ->get(['i.id', 'i.survey_id', 'i.user_id', 'i.sent_at', 'u.user_id as profile', 'u.email', 'u.first_name', 'u.gender', 'u.token']);
        if ($invites->isEmpty()) {
            return $this->error('Il campione non contiene iscritti da esportare.');
        }
        if ($invites->whereNotNull('sent_at')->count() > 0) {
            return $this->error('Il campione contiene inviti già confermati come inviati: esportazione non consentita.');
        }
        $missing = $invites->filter(function ($r) {
            return $r->profile === null || trim((string) $r->email) === '';
        })->count();
        if ($missing > 0) {
            return $this->error($missing === 1
                ? '1 iscritto del campione non ha più un profilo o un indirizzo email: annulla il campione e preparane uno nuovo.'
                : $missing . ' iscritti del campione non hanno più un profilo o un indirizzo email: annulla il campione e preparane uno nuovo.');
        }

        // incentivo e durata memorizzati nel campione
        $surveyIds = array_values(array_unique(array_map('strval', $invites->pluck('survey_id')->all())));
        $snapshots = DB::table('cint_sample_batch_surveys')->where('batch_id', $batchId)->get()->keyBy(function ($s) {
            return (string) $s->survey_id;
        });
        foreach ($surveyIds as $sid) {
            if (!isset($snapshots[$sid]) || (int) $snapshots[$sid]->incentive_bytes <= 0) {
                return $this->error('Survey ' . $sid . ': incentivo del campione non disponibile. Esportazione annullata.');
            }
        }

        // link individuali in blocco (prima di contattare Cint: una chiave mancante non produce chiamate)
        try {
            $urls = $this->links->urlsFor($invites->pluck('id')->all());
        } catch (\RuntimeException $e) {
            return $this->error('Chiave dei link individuali non configurata (CINT_EXCHANGE_ACCESS_LINK_KEY): nessun file esportato.');
        }
        if (count($urls) !== $invites->count()) {
            return $this->error('Non è stato possibile generare tutti i link individuali. Nessun file esportato.');
        }

        // Supplier Link e redirect di ogni survey, prima di produrre qualsiasi riga
        foreach ($surveyIds as $sid) {
            $problem = $this->checkSupplierLink($sid);
            if ($problem !== null) {
                return $this->error('Survey ' . $sid . ': ' . $problem . ' Nessun file esportato.');
            }
        }

        $lines = [implode(';', self::HEADER)];
        foreach ($invites as $r) {
            $s = $snapshots[(string) $r->survey_id];
            $lines[] = self::line([
                (string) $r->user_id,
                trim((string) $r->email),
                (string) $r->first_name,
                (int) $r->gender === 1 ? 'o' : ((int) $r->gender === 2 ? 'a' : ''),
                (string) $r->survey_id,
                self::PRJ_PREFIX . $r->survey_id,
                self::ARGO,
                (string) (int) $s->incentive_bytes,
                $s->length_of_interview !== null ? (string) (int) ceil((float) $s->length_of_interview) : '',
                (string) $r->token,
                $urls[(string) $r->id],
            ]);
        }
        $csv = implode("\n", $lines);

        // stato 1 -> 2 (o nuova esportazione): solo se il campione e' ancora esportabile
        $now = CintClock::sql();
        $changed = DB::table('cint_sample_batches')->where('id', $batchId)
            ->whereIn('status', [CintSampleBatchService::PREPARED, CintSampleBatchService::EXPORTED])
            ->update([
                'status'       => CintSampleBatchService::EXPORTED,
                'exported_at'  => $now,
                'export_count' => DB::raw('export_count + 1'),
                'updated_at'   => $now,
            ]);
        if ($changed !== 1) {
            return $this->error('Il campione è cambiato durante l\'esportazione (annullato, scaduto o invio confermato): nessun file esportato.');
        }

        return [
            'status'   => 'exported',
            'csv_text' => $csv,
            'filename' => 'cint_campione_' . $batchId . '_' . gmdate('Ymd_His') . '.csv',
            'rows'     => $invites->count(),
            'surveys'  => count($surveyIds),
            'batch'    => $this->batches->find($batchId),
        ];
    }

    /**
     * Redirect di un Supplier Link confrontati con quelli configurati su cint.millebytes.com.
     *
     * @param array $redirects link.redirects di CintEntryLinkService (chiave => URL o null)
     * @return string[] problemi (vuoto = conformi)
     */
    public static function redirectProblems(array $redirects): array
    {
        $problems = [];
        foreach (self::REDIRECT_PATHS as $key => $path) {
            $label = 'redirect ' . self::REDIRECT_LABELS[$key];
            $url = isset($redirects[$key]) && is_string($redirects[$key]) ? $redirects[$key] : null;
            if ($url === null || $url === '') {
                $problems[] = $label . ' assente';
                continue;
            }
            $p = parse_url($url);
            if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || strtolower($p['host'] ?? '') !== CintRedirectVerifier::HOST
                || isset($p['port']) || isset($p['user']) || isset($p['fragment'])) {
                $problems[] = $label . ' non diretto a https://' . CintRedirectVerifier::HOST;
                continue;
            }
            if (($p['path'] ?? '') !== $path) {
                $problems[] = $label . ' diretto a ' . ($p['path'] ?? '/') . ' invece di ' . $path;
                continue;
            }
            $seen = [];
            foreach (explode('&', (string) ($p['query'] ?? '')) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $kv = explode('=', $pair, 2);
                $seen[strtolower($kv[0])][] = isset($kv[1]) ? $kv[1] : '';
            }
            if (isset($seen[CintRedirectVerifier::HASH_PARAM])) {
                $problems[] = $label . ' contiene già il parametro hash';
            }
            foreach (self::REDIRECT_PARAMS as $name => $allowed) {
                $values = $seen[$name] ?? [];
                if (count($values) !== 1 || !in_array($values[0], $allowed, true)) {
                    $problems[] = $label . ': parametro ' . $name . ' assente, ripetuto o diverso da ' . implode(' / ', $allowed);
                }
            }
        }

        return $problems;
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    /** null se il Supplier Link e' disponibile con i redirect attesi, altrimenti il problema per l'operatore. */
    private function checkSupplierLink(string $surveyId)
    {
        try {
            $link = $this->entryLinks()->ensureLink($surveyId);
        } catch (\RuntimeException $e) {
            return 'configurazione Cint incompleta (supplier code o API Key mancanti).';
        } catch (\Throwable $e) {
            Log::warning('cintExchange: esportazione, Supplier Link - ' . get_class($e));

            return 'impossibile verificare il Supplier Link, riprova tra qualche minuto.';
        }
        if (!$link['ok'] || $link['link'] === null) {
            switch ($link['status']) {
                case CintEntryLinkService::STATUS_CONNECTION_ERROR:
                    return 'Cint non raggiungibile durante la verifica del Supplier Link, riprova tra qualche minuto.';
                case CintEntryLinkService::STATUS_API_ERROR:
                case CintEntryLinkService::STATUS_HTTP_ERROR:
                    return 'Cint ha rifiutato la richiesta del Supplier Link (HTTP ' . ($link['http_status'] ?? 'n.d.')
                        . '). La survey potrebbe non essere più disponibile.';
                default:
                    return 'risposta di Cint non valida per il Supplier Link.';
            }
        }
        $problems = self::redirectProblems($link['link']['redirects']);
        if ($problems) {
            return 'i redirect del Supplier Link non corrispondono a quelli configurati su ' . CintRedirectVerifier::HOST
                . ' (' . implode('; ', array_slice($problems, 0, 3)) . (count($problems) > 3 ? '; …' : '') . '). Non vengono modificati: verifica la configurazione su Cint.';
        }

        return null;
    }

    private function entryLinks(): CintEntryLinkService
    {
        if ($this->entryLinks === null) {
            $this->entryLinks = new CintEntryLinkService();
        }

        return $this->entryLinks;
    }

    /** Riga CSV come Gestione Campioni (separatore ;, virgolette se servono); a capo interni sostituiti da spazi. */
    private static function line(array $values): string
    {
        return implode(';', array_map(function ($v) {
            $v = str_replace(["\r\n", "\r", "\n"], ' ', (string) $v);

            return strpos($v, ';') !== false || strpos($v, '"') !== false ? '"' . str_replace('"', '""', $v) . '"' : $v;
        }, $values));
    }

    private function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}

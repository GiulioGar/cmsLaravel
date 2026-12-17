<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Carica lo storico inviti Cint (cint_exchange_invites, cint_sample_batches, cint_survey_groups) in un
 * InviteExclusions, con un numero FISSO di query indipendente dal numero di iscritti e di sondaggi:
 * nella distribuzione massiva si chiama una sola volta con tutte le opportunita' selezionate.
 * Solo lettura.
 *
 * Prenotazione attiva: invito con sent_at NULL in un campione preparato (status 1) non scaduto
 * oppure esportato (status 2, non scade). Le prenotazioni di campioni scaduti, annullati o in stato
 * diverso non contano, anche se le righe non sono ancora state cancellate.
 */
class InviteHistoryLoader
{
    const TABLES = ['cint_exchange_invites', 'cint_sample_batches', 'cint_survey_groups'];

    /**
     * @param array $surveys survey_id => survey_group_ids attuali del Feed (array, anche vuoto)
     */
    public function load(array $surveys, int $intervalHours, int $maxPer24h, int $now = null): InviteExclusions
    {
        $now = $now ?? time();
        if (!$this->tablesExist()) {
            return InviteExclusions::none($intervalHours, $maxPer24h, $now, false);
        }
        $nowSql = CintClock::sql($now);

        // 1. ultimo invito Cint confermato per iscritto (indice user_id, sent_at)
        $lastSent = [];
        foreach (DB::table('cint_exchange_invites')->whereNotNull('sent_at')->groupBy('user_id')
                     ->selectRaw('user_id, MAX(sent_at) AS last_sent')->cursor() as $r) {
            $lastSent[$r->user_id] = CintClock::timestamp($r->last_sent);
        }

        // 2. inviti confermati nelle ultime 24 ore (indice sent_at, user_id)
        $sent24 = [];
        foreach (DB::table('cint_exchange_invites')->where('sent_at', '>=', CintClock::sql($now - 86400))
                     ->groupBy('user_id')->selectRaw('user_id, COUNT(*) AS n')->cursor() as $r) {
            $sent24[$r->user_id] = (int) $r->n;
        }

        // 3. prenotazioni attive (qualunque sondaggio)
        $reserved = [];
        foreach ($this->activeReservations($nowSql)->distinct()->pluck('i.user_id') as $uid) {
            $reserved[$uid] = true;
        }

        // 4. gruppi: storici dei sondaggi richiesti + attuali del Feed, poi tutti i sondaggi di quei gruppi
        $surveyIds = array_values(array_unique(array_map('intval', array_keys($surveys))));
        $surveyGroups = [];
        foreach ($surveys as $surveyId => $groups) {
            foreach ((array) $groups as $g) {
                if (is_numeric($g)) {
                    $surveyGroups[(int) $surveyId][] = (int) $g;
                }
            }
        }
        if ($surveyIds) {
            foreach (DB::table('cint_survey_groups')->whereIn('survey_id', $surveyIds)->get(['survey_group_id', 'survey_id']) as $r) {
                $surveyGroups[(int) $r->survey_id][] = (int) $r->survey_group_id;
            }
        }
        $groupIds = [];
        foreach ($surveyGroups as $groups) {
            foreach ($groups as $g) {
                $groupIds[$g] = true;
            }
        }
        $related = $surveyIds;
        if ($groupIds) {
            foreach (DB::table('cint_survey_groups')->whereIn('survey_group_id', array_keys($groupIds))->get(['survey_group_id', 'survey_id']) as $r) {
                $surveyGroups[(int) $r->survey_id][] = (int) $r->survey_group_id;
                $related[] = (int) $r->survey_id;
            }
        }
        foreach ($surveyGroups as $sid => $groups) {
            $surveyGroups[$sid] = array_values(array_unique($groups));
        }

        // 5. iscritti gia' invitati (confermati) o riservati (prenotazione attiva) sui sondaggi coinvolti
        $surveyUsers = [];
        $related = array_values(array_unique($related));
        foreach (array_chunk($related, 1000) as $chunk) {
            $rows = DB::table('cint_exchange_invites as i')
                ->join('cint_sample_batches as b', 'b.id', '=', 'i.batch_id')
                ->whereIn('i.survey_id', $chunk)
                ->where(function ($q) use ($nowSql) {
                    $q->whereNotNull('i.sent_at')
                        ->orWhere('b.status', 2)
                        ->orWhere(function ($q) use ($nowSql) {
                            $q->where('b.status', 1)->where('b.expires_at', '>', $nowSql);
                        });
                })
                ->select('i.survey_id', 'i.user_id')
                ->cursor();
            foreach ($rows as $r) {
                $surveyUsers[(int) $r->survey_id][$r->user_id] = true;
            }
        }

        return new InviteExclusions($lastSent, $sent24, $reserved, $surveyUsers, $surveyGroups, $intervalHours, $maxPer24h, $now, true);
    }

    /**
     * Statistiche degli inviti per survey (una query per blocchi da 1000 survey), per il fabbisogno:
     * sent_total, last_sent (timestamp), pending_recent (confermati da meno di $pendingHours senza esito),
     * reserved_active (prenotazioni attive), completes_recorded (esito 2). Survey senza inviti: assenti.
     *
     * @return array|null survey_id => statistiche; null se le tabelle non esistono
     */
    public function surveyStats(array $surveyIds, int $pendingHours, int $now = null)
    {
        if (!$this->tablesExist()) {
            return null;
        }
        $now = $now ?? time();
        $nowSql = CintClock::sql($now);
        $pendingFrom = CintClock::sql($now - max(0, $pendingHours) * 3600);
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $surveyIds))), 1000) as $chunk) {
            $rows = DB::table('cint_exchange_invites as i')
                ->join('cint_sample_batches as b', 'b.id', '=', 'i.batch_id')
                ->whereIn('i.survey_id', $chunk)
                ->groupBy('i.survey_id')
                ->selectRaw('i.survey_id,
                    SUM(i.sent_at IS NOT NULL) AS sent_total,
                    MAX(i.sent_at) AS last_sent,
                    SUM(i.sent_at >= ? AND i.outcome IS NULL) AS pending_recent,
                    SUM(i.sent_at IS NULL AND (b.status = 2 OR (b.status = 1 AND b.expires_at > ?))) AS reserved_active,
                    SUM(i.outcome = 2) AS completes_recorded', [$pendingFrom, $nowSql])
                ->get();
            foreach ($rows as $r) {
                $out[(int) $r->survey_id] = [
                    'sent_total'         => (int) $r->sent_total,
                    'last_sent'          => $r->last_sent ? CintClock::timestamp($r->last_sent) : null,
                    'pending_recent'     => (int) $r->pending_recent,
                    'reserved_active'    => (int) $r->reserved_active,
                    'completes_recorded' => (int) $r->completes_recorded,
                ];
            }
        }

        return $out;
    }

    private function activeReservations(string $nowSql)
    {
        return DB::table('cint_exchange_invites as i')
            ->join('cint_sample_batches as b', 'b.id', '=', 'i.batch_id')
            ->whereNull('i.sent_at')
            ->where(function ($q) use ($nowSql) {
                $q->where('b.status', 2)
                    ->orWhere(function ($q) use ($nowSql) {
                        $q->where('b.status', 1)->where('b.expires_at', '>', $nowSql);
                    });
            });
    }

    private function tablesExist(): bool
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }
}

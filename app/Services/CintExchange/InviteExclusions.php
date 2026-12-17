<?php

namespace App\Services\CintExchange;

/**
 * Esclusioni degli iscritti dovute allo storico inviti, gia' caricate in memoria (InviteHistoryLoader)
 * e riutilizzabili per piu' opportunita' senza altre query. Solo lettura.
 *
 * Motivi, nell'ordine in cui vengono assegnati (ogni iscritto conta per un solo motivo):
 *  reserved      riservato in un campione preparato non scaduto o esportato in attesa di conferma
 *  same_survey   gia' invitato (o riservato) alla stessa survey
 *  survey_group  gia' invitato (o riservato) a una survey dello stesso survey group, anche storico
 *  daily_limit   almeno max_invites_24h inviti Cint confermati nelle ultime 24 ore
 *  interval      ultimo contatto (piu' recente tra t_user_invites.updated_at e cint_exchange_invites.sent_at)
 *                piu' vicino dell'intervallo minimo
 * Chi non ha storico e' sempre ammesso. Gli user_id si confrontano senza distinzione tra maiuscole
 * e minuscole, come la collation di t_user_info.
 */
class InviteExclusions
{
    const RESERVED = 'reserved';
    const SAME_SURVEY = 'same_survey';
    const SURVEY_GROUP = 'survey_group';
    const DAILY_LIMIT = 'daily_limit';
    const INTERVAL = 'interval';

    const LABELS = [
        self::RESERVED     => 'Riservati in campioni aperti',
        self::SAME_SURVEY  => 'Già invitati a questa survey',
        self::SURVEY_GROUP => 'Già invitati a una survey dello stesso gruppo',
        self::DAILY_LIMIT  => 'Limite inviti Cint nelle 24 ore',
        self::INTERVAL     => 'Contattati di recente (intervallo minimo)',
    ];

    /** @var array uid => timestamp ultimo invito Cint confermato */
    private $lastSent;
    /** @var array uid => inviti Cint confermati nelle ultime 24 ore */
    private $sent24;
    /** @var array uid => true */
    private $reserved;
    /** @var array survey_id => [uid => true] inviti confermati o prenotazioni attive */
    private $surveyUsers;
    /** @var array survey_id => [group_id, ...] associazioni storiche (cint_survey_groups) */
    private $surveyGroups;
    /** @var array group_id => [survey_id, ...] */
    private $groupSurveys;
    private $intervalHours;
    private $maxPer24h;
    private $now;
    private $available;

    public function __construct(array $lastSent, array $sent24, array $reserved, array $surveyUsers, array $surveyGroups,
                                int $intervalHours, int $maxPer24h, int $now, bool $available = true)
    {
        $this->lastSent = self::upperKeys($lastSent);
        $this->sent24 = self::upperKeys($sent24);
        $this->reserved = self::upperKeys($reserved);
        $this->surveyUsers = [];
        foreach ($surveyUsers as $surveyId => $users) {
            $this->surveyUsers[(int) $surveyId] = self::upperKeys($users);
        }
        $this->surveyGroups = [];
        $this->groupSurveys = [];
        foreach ($surveyGroups as $surveyId => $groups) {
            foreach ($groups as $groupId) {
                $this->surveyGroups[(int) $surveyId][(int) $groupId] = true;
                $this->groupSurveys[(int) $groupId][(int) $surveyId] = true;
            }
        }
        $this->intervalHours = max(0, min(720, $intervalHours));
        $this->maxPer24h = max(1, $maxPer24h);
        $this->now = $now;
        $this->available = $available;
    }

    /** Nessuno storico Cint (tabelle non ancora create): restano intervallo su t_user_invites e utenti senza storico ammessi. */
    public static function none(int $intervalHours, int $maxPer24h, int $now, bool $available = true): self
    {
        return new self([], [], [], [], [], $intervalHours, $maxPer24h, $now, $available);
    }

    public function intervalHours(): int
    {
        return $this->intervalHours;
    }

    public function maxPer24h(): int
    {
        return $this->maxPer24h;
    }

    /** false se le tabelle dello storico Cint non esistono ancora. */
    public function historyAvailable(): bool
    {
        return $this->available;
    }

    /**
     * Insiemi di esclusione di un sondaggio, da calcolare una volta e passare a reason() per ogni iscritto.
     *
     * @param array $jsonGroupIds survey_group_ids attuali del Feed (si sommano a quelli storici)
     */
    public function forSurvey(int $surveyId, array $jsonGroupIds = []): array
    {
        $groups = isset($this->surveyGroups[$surveyId]) ? $this->surveyGroups[$surveyId] : [];
        foreach ($jsonGroupIds as $g) {
            if (is_numeric($g)) {
                $groups[(int) $g] = true;
            }
        }
        $groupUsers = [];
        foreach (array_keys($groups) as $groupId) {
            foreach (array_keys($this->groupSurveys[$groupId] ?? []) as $other) {
                if ($other !== $surveyId && isset($this->surveyUsers[$other])) {
                    $groupUsers += $this->surveyUsers[$other];
                }
            }
        }

        return [
            'survey_id' => $surveyId,
            'groups'    => array_keys($groups),
            'same'      => $this->surveyUsers[$surveyId] ?? [],
            'group'     => $groupUsers,
        ];
    }

    /**
     * Motivo di esclusione dell'iscritto per il sondaggio preparato con forSurvey(), o null se ammesso.
     *
     * @param string|null $legacyLastInvite t_user_invites.updated_at
     */
    public function reason(string $uid, $legacyLastInvite, array $survey)
    {
        return $this->reasonFor(strtoupper($uid), $this->lastContact($uid, $legacyLastInvite), $survey);
    }

    /**
     * Come reason(), con user_id gia' in maiuscolo e ultimo contatto gia' calcolato (lastContact()): per
     * valutare molti iscritti su molte opportunita' senza ripetere conversioni di stringhe e date.
     *
     * @param int|null $lastContact timestamp, null se mai contattato
     */
    public function reasonFor(string $key, $lastContact, array $survey)
    {
        if (isset($this->reserved[$key])) {
            return self::RESERVED;
        }
        if (isset($survey['same'][$key])) {
            return self::SAME_SURVEY;
        }
        if (isset($survey['group'][$key])) {
            return self::SURVEY_GROUP;
        }
        if (($this->sent24[$key] ?? 0) >= $this->maxPer24h) {
            return self::DAILY_LIMIT;
        }
        if ($lastContact !== null && $lastContact > $this->now - $this->intervalHours * 3600) {
            return self::INTERVAL;
        }

        return null;
    }

    /**
     * Stato dell'iscritto indipendente dal sondaggio (solo per i riepiloghi): reserved, daily_limit, interval o null.
     * Stesse regole e stessa precedenza di reasonFor(), senza le esclusioni per sondaggio e survey group.
     *
     * @param int|null $lastContact timestamp, null se mai contattato
     */
    public function standing(string $key, $lastContact)
    {
        if (isset($this->reserved[$key])) {
            return self::RESERVED;
        }
        if (($this->sent24[$key] ?? 0) >= $this->maxPer24h) {
            return self::DAILY_LIMIT;
        }
        if ($lastContact !== null && $lastContact > $this->now - $this->intervalHours * 3600) {
            return self::INTERVAL;
        }

        return null;
    }

    /** Ultimo contatto: il piu' recente tra t_user_invites.updated_at e l'ultimo invito Cint confermato (timestamp o null). */
    public function lastContact(string $uid, $legacyLastInvite)
    {
        // DATETIME scritto dal Campionamento tradizionale con now() di Laravel: UTC (vedi CintClock)
        $legacy = CintClock::timestamp($legacyLastInvite);
        $cint = $this->lastSent[strtoupper($uid)] ?? null;
        if ($legacy === null) {
            return $cint;
        }

        return $cint === null ? $legacy : max($legacy, $cint);
    }

    private static function upperKeys(array $map): array
    {
        $out = [];
        foreach ($map as $uid => $value) {
            $out[strtoupper((string) $uid)] = $value;
        }

        return $out;
    }
}

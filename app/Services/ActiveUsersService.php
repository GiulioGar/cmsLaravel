<?php

namespace App\Services;

/**
 * Definizione unica di "utente attivo" del panel.
 *
 * Attivo = almeno una partecipazione a un'intervista (completa, completa Cint,
 * screenout, quotafull) negli ultimi 12 mesi, calcolati da oggi a ritroso.
 * Calcolo in tempo reale su t_user_history: nessun contatore storico
 * (t_user_info.actions conta da sempre e include eventi non di partecipazione).
 *
 * Usata da Dashboard, Panelbook e Gestione Utenti.
 */
class ActiveUsersService
{
    const MONTHS = 12;

    const EVENTS = [
        'interview_complete',
        'interview_complete_cint',
        'interview_screenout',
        'interview_quotafull',
    ];

    /** Testo breve per didascalie e note. */
    const LABEL = 'almeno un\'intervista negli ultimi 12 mesi';

    /**
     * Subquery con gli user_id attivi, da usare in JOIN.
     *
     * @return array [sql, bindings]
     */
    public function subquery(): array
    {
        $placeholders = implode(',', array_fill(0, count(self::EVENTS), '?'));

        $sql = "SELECT DISTINCT user_id FROM t_user_history
                WHERE event_type IN ($placeholders)
                  AND event_date >= DATE_SUB(NOW(), INTERVAL " . (int) self::MONTHS . " MONTH)";

        return [$sql, self::EVENTS];
    }
}

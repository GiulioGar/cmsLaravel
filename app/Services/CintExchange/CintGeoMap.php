<?php

namespace App\Services\CintExchange;

/**
 * Corrispondenze geografiche verificate tra Millebytes e le qualificazioni Cint (mercato ita_it).
 *
 * Fonte unica: t_user_info.province_id (la codifica di PanelbookService::PROVINCES). Regione e
 * macroarea sono derivate dalla provincia, NON da t_user_info.reg / area, che contengono errori
 * noti (Campobasso salvato come Sardegna, Verbano-Cusio-Ossola con reg/area 99, provincia mista
 * "Imperia / Isernia", provincia "Altro"). I dati anagrafici non vengono modificati.
 *
 * Verifica (2026-12-15): opzioni Lookup AllQuestionOptions/13/12429 e /12425 confrontate con
 * regione e citta' degli iscritti attivi. Sono incluse solo corrispondenze esatte:
 *  - provincia CMS 5, 6 (Ascoli/Fermo) e 105 (Fermo) -> Cint 5 Ascoli Piceno: Cint usa il vecchio
 *    elenco di 107 province, in cui Fermo fa parte di Ascoli Piceno;
 *  - Bari (9), Foggia (33), Milano (53): il territorio attuale e' contenuto nella provincia Cint;
 *  - escluse dalla PROVINCIA Cint (ma non dalla regione): Cagliari, Nuoro, Oristano, Sassari
 *    (confini cambiati con le province sarde del 2005) e Barletta-Andria-Trani (in parte ex Foggia);
 *  - escluse del tutto: 39 "Imperia / Isernia" (Liguria o Molise) e 104 "Altro".
 * Un iscritto senza corrispondenza resta selezionabile per i sondaggi senza requisiti geografici.
 */
class CintGeoMap
{
    const QUESTION_MACROAREA = 12423;
    const QUESTION_REGION = 12429;
    const QUESTION_PROVINCE = 12425;

    /** province_id Millebytes => [regione Cint 12429, provincia Cint 12425 o null] */
    const PROVINCES = [
        1 => [12, 2], 2 => [3, 27], 3 => [20, 99], 4 => [18, 4],
        5 => [10, 5], 6 => [10, 5], 7 => [12, 6], 8 => [4, 7],
        9 => [15, 8], 10 => [21, 9], 11 => [4, 10], 12 => [9, 11],
        13 => [12, 12], 14 => [5, 13], 15 => [13, 14], 16 => [9, 15],
        17 => [15, 16], 18 => [16, null], 19 => [17, 18], 20 => [11, 19],
        21 => [4, 21], 22 => [17, 22], 23 => [3, 23], 24 => [1, 29],
        25 => [9, 24], 26 => [3, 25], 27 => [9, 26], 29 => [12, 28],
        30 => [17, 30], 31 => [5, 31], 32 => [18, 32], 33 => [15, 33],
        34 => [5, 34], 35 => [7, 35], 36 => [8, 36], 37 => [6, 37],
        38 => [18, 38], 40 => [1, 41], 41 => [8, 42], 42 => [7, 43],
        43 => [15, 44], 44 => [9, 45], 45 => [18, 46], 46 => [9, 47],
        47 => [18, 48], 48 => [10, 49], 49 => [9, 50], 50 => [18, 51],
        51 => [2, 52], 52 => [17, 54], 53 => [9, 55], 54 => [5, 56],
        55 => [4, 57], 56 => [12, 58], 57 => [16, null], 58 => [16, null],
        59 => [21, 63], 60 => [17, 64], 61 => [5, 65], 62 => [9, 66],
        63 => [19, 67], 64 => [10, 68], 65 => [1, 69], 66 => [5, 70],
        67 => [18, 71], 68 => [18, 72], 69 => [6, 73], 70 => [2, 74],
        71 => [18, 75], 72 => [17, 76], 73 => [5, 77], 74 => [3, 78],
        75 => [3, 78], 76 => [5, 79], 77 => [7, 80], 78 => [5, 81],
        79 => [7, 82], 80 => [21, 83], 81 => [4, 84], 82 => [16, null],
        83 => [8, 86], 84 => [18, 87], 85 => [17, 88], 86 => [9, 89],
        87 => [15, 90], 88 => [1, 91], 89 => [19, 92], 90 => [12, 93],
        91 => [17, 94], 92 => [14, 95], 93 => [21, 96], 94 => [6, 97],
        95 => [6, 98], 96 => [9, 100], 97 => [21, 101], 98 => [12, 102],
        99 => [12, 103], 100 => [21, 104], 101 => [3, 105], 102 => [21, 106],
        103 => [7, 107], 105 => [10, 5], 106 => [15, null],
    ];

    /** Regione Cint 12429 => macroarea Cint 12423 (1 Centro, 2 Isole, 3 Nord-Est, 4 Nord-Ovest, 5 Sud). */
    const REGION_MACROAREA = [
        1 => 5, 2 => 5, 3 => 5, 4 => 5, 5 => 3, 6 => 3, 7 => 1, 8 => 4, 9 => 4, 10 => 1, 11 => 5,
        12 => 4, 13 => 3, 14 => 3, 15 => 5, 16 => 2, 17 => 2, 18 => 1, 19 => 1, 20 => 4, 21 => 3,
    ];

    /**
     * Valori geografici Cint di un iscritto (stringhe, come i precodes del Feed); null dove la
     * corrispondenza non e' verificabile.
     *
     * @param mixed $provinceId t_user_info.province_id
     * @return array [12423 => ?string, 12429 => ?string, 12425 => ?string]
     */
    public static function forProvince($provinceId): array
    {
        $id = is_numeric($provinceId) ? (int) $provinceId : 0;
        if (!isset(self::PROVINCES[$id])) {
            return [self::QUESTION_MACROAREA => null, self::QUESTION_REGION => null, self::QUESTION_PROVINCE => null];
        }
        list($region, $province) = self::PROVINCES[$id];

        return [
            self::QUESTION_MACROAREA => (string) self::REGION_MACROAREA[$region],
            self::QUESTION_REGION    => (string) $region,
            self::QUESTION_PROVINCE  => $province === null ? null : (string) $province,
        ];
    }

    /** Precodes Cint di una domanda geografica che nessuna provincia Millebytes rappresenta in modo esatto. */
    public static function unmappedPrecodes(int $questionId, array $precodes): array
    {
        if ($questionId === self::QUESTION_PROVINCE) {
            $known = array_filter(array_column(self::PROVINCES, 1), function ($v) { return $v !== null; });
        } elseif ($questionId === self::QUESTION_REGION) {
            $known = array_column(self::PROVINCES, 0);
        } elseif ($questionId === self::QUESTION_MACROAREA) {
            $known = array_values(self::REGION_MACROAREA);
        } else {
            return [];
        }
        $known = array_flip(array_map('strval', $known));

        return array_values(array_filter(array_map('strval', $precodes), function ($p) use ($known) {
            return !isset($known[$p]);
        }));
    }
}

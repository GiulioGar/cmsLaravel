<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Aggregazioni della pagina Panelbook (sola lettura).
 *
 * Definizioni riprese dalla Dashboard:
 *  - panelista = t_user_info con active = 1 e confirm = 1
 *  - utente attivo = vedi ActiveUsersService (intervista negli ultimi 12 mesi),
 *    calcolato solo per il panel intero (per i target il dato non e' mostrato)
 *  - fasce d'eta' = stesse della Dashboard
 *  - target = elencotag, appartenenza in utenti_target (uid, target_id)
 *
 * Ogni percentuale e' calcolata sulla base completa (panel, target o sesso):
 * i valori mancanti restano visibili come voce a parte.
 */
class PanelbookService
{
    private $activeUsers;

    public function __construct(ActiveUsersService $activeUsers)
    {
        $this->activeUsers = $activeUsers;
    }

    const AGE_BANDS = [
        'u18'   => 'Under 18',
        'a1824' => '18-24',
        'a2534' => '25-34',
        'a3544' => '35-44',
        'a4554' => '45-54',
        'a5565' => '55-65',
        'o65'   => 'Over 65',
        'nd'    => 'Non indicata',
    ];

    const GENDERS = [2 => 'Donne', 1 => 'Uomini', 0 => 'Non indicato'];

    const AREAS = [1 => 'Nord Ovest', 2 => 'Nord Est', 3 => 'Centro', 4 => 'Sud e Isole'];

    const REGIONS = [
        1 => 'Abruzzo', 2 => 'Basilicata', 3 => 'Calabria', 4 => 'Campania', 5 => 'Emilia-Romagna',
        6 => 'Friuli-Venezia Giulia', 7 => 'Lazio', 8 => 'Liguria', 9 => 'Lombardia', 10 => 'Marche',
        11 => 'Molise', 12 => 'Piemonte', 13 => 'Puglia', 14 => 'Sardegna', 15 => 'Sicilia', 16 => 'Toscana',
        17 => 'Trentino-Alto Adige', 18 => 'Umbria', 19 => "Valle d'Aosta", 20 => 'Veneto',
    ];

    /** Codifica province_id come nel modulo Campionamento (verificata sulle citta' presenti a DB). */
    const PROVINCES = [
        1 => 'Alessandria', 2 => 'Crotone', 3 => 'Aosta', 4 => 'Arezzo', 5 => 'Ascoli Piceno', 6 => 'Ascoli Piceno',
        7 => 'Asti', 8 => 'Avellino', 9 => 'Bari', 10 => 'Belluno', 11 => 'Benevento', 12 => 'Bergamo',
        13 => 'Biella', 14 => 'Bologna', 15 => 'Bolzano', 16 => 'Brescia', 17 => 'Brindisi', 18 => 'Cagliari',
        19 => 'Caltanissetta', 20 => 'Campobasso', 21 => 'Caserta', 22 => 'Catania', 23 => 'Catanzaro',
        24 => 'Chieti', 25 => 'Como', 26 => 'Cosenza', 27 => 'Cremona', 29 => 'Cuneo', 30 => 'Enna',
        31 => 'Ferrara', 32 => 'Firenze', 33 => 'Foggia', 34 => "Forlì-Cesena", 35 => 'Frosinone', 36 => 'Genova',
        37 => 'Gorizia', 38 => 'Grosseto', 39 => 'Imperia / Isernia', 40 => "L'Aquila", 41 => 'La Spezia',
        42 => 'Latina', 43 => 'Lecce', 44 => 'Lecco', 45 => 'Livorno', 46 => 'Lodi', 47 => 'Lucca',
        48 => 'Macerata', 49 => 'Mantova', 50 => 'Massa Carrara', 51 => 'Matera', 52 => 'Messina', 53 => 'Milano',
        54 => 'Modena', 55 => 'Napoli', 56 => 'Novara', 57 => 'Nuoro', 58 => 'Oristano', 59 => 'Padova',
        60 => 'Palermo', 61 => 'Parma', 62 => 'Pavia', 63 => 'Perugia', 64 => 'Pesaro e Urbino', 65 => 'Pescara',
        66 => 'Piacenza', 67 => 'Pisa', 68 => 'Pistoia', 69 => 'Pordenone', 70 => 'Potenza', 71 => 'Prato',
        72 => 'Ragusa', 73 => 'Ravenna', 74 => 'Reggio Calabria', 75 => 'Reggio Calabria', 76 => 'Reggio Emilia',
        77 => 'Rieti', 78 => 'Rimini', 79 => 'Roma', 80 => 'Rovigo', 81 => 'Salerno', 82 => 'Sassari',
        83 => 'Savona', 84 => 'Siena', 85 => 'Siracusa', 86 => 'Sondrio', 87 => 'Taranto', 88 => 'Teramo',
        89 => 'Terni', 90 => 'Torino', 91 => 'Trapani', 92 => 'Trento', 93 => 'Treviso', 94 => 'Trieste',
        95 => 'Udine', 96 => 'Varese', 97 => 'Venezia', 98 => 'Verbano-Cusio-Ossola', 99 => 'Vercelli',
        100 => 'Verona', 101 => 'Vibo Valentia', 102 => 'Vicenza', 103 => 'Viterbo', 104 => 'Altro',
        105 => 'Fermo', 106 => 'Barletta-Andria-Trani',
    ];

    /** Elenco dei target definiti nel gestionale, con i panelisti che vi appartengono. */
    public function targets(): array
    {
        $rows = DB::select("
            SELECT e.id, e.tag, COUNT(DISTINCT u.user_id) AS members
            FROM elencotag e
            LEFT JOIN utenti_target ut ON ut.target_id = e.id
            LEFT JOIN t_user_info u ON u.user_id = ut.uid AND u.active = 1 AND u.confirm = 1
            GROUP BY e.id, e.tag
            ORDER BY e.tag
        ");

        return array_map(function ($r) {
            return ['id' => (int) $r->id, 'name' => trim($r->tag), 'members' => (int) $r->members];
        }, $rows);
    }

    public function findTarget(int $id)
    {
        return DB::table('elencotag')->where('id', $id)->first(['id', 'tag']);
    }

    /** UID distinti assegnati al target, anche se oggi fuori dal panel. */
    public function assignedCount(int $targetId): int
    {
        return (int) DB::table('utenti_target')->where('target_id', $targetId)->distinct()->count('uid');
    }

    /**
     * Distribuzioni del panel (o di un target) ricavate da UNA sola query aggregata
     * sesso x eta' x regione x area x provincia.
     */
    public function breakdown(int $targetId = null): array
    {
        $age = "TIMESTAMPDIFF(YEAR, STR_TO_DATE(u.birth_date, '%Y-%m-%d'), CURDATE())";
        $join = '';
        $bindings = [];
        $activeExpr = '0';

        if ($targetId !== null) {
            $join = 'INNER JOIN (SELECT DISTINCT uid FROM utenti_target WHERE target_id = ?) t ON t.uid = u.user_id';
            $bindings[] = $targetId;
        } else {
            list($activeSql, $activeBindings) = $this->activeUsers->subquery();
            $join = "LEFT JOIN ($activeSql) ra ON ra.user_id = u.user_id";
            $bindings = array_merge($bindings, $activeBindings);
            $activeExpr = 'CASE WHEN ra.user_id IS NULL THEN 0 ELSE 1 END';
        }

        $rows = DB::select("
            SELECT
                u.gender,
                CASE
                    WHEN $age IS NULL OR $age < 0 THEN 'nd'
                    WHEN $age < 18 THEN 'u18'
                    WHEN $age <= 24 THEN 'a1824'
                    WHEN $age <= 34 THEN 'a2534'
                    WHEN $age <= 44 THEN 'a3544'
                    WHEN $age <= 54 THEN 'a4554'
                    WHEN $age <= 65 THEN 'a5565'
                    ELSE 'o65'
                END AS age_band,
                u.area, u.reg, u.province_id,
                COUNT(*) AS n,
                SUM($activeExpr) AS active_n
            FROM t_user_info u
            $join
            WHERE u.active = 1 AND u.confirm = 1
            GROUP BY u.gender, age_band, u.area, u.reg, u.province_id
        ", $bindings);

        $total = 0;
        $active = 0;
        $genders = array_fill_keys(array_keys(self::GENDERS), 0);
        $genderActive = $genders;
        $ages = array_fill_keys(array_keys(self::AGE_BANDS), 0);
        $cross = [];
        foreach (array_keys(self::GENDERS) as $g) {
            $cross[$g] = $ages;
        }
        $areas = [];
        $regions = [];
        $provinces = [];

        foreach ($rows as $r) {
            $n = (int) $r->n;
            $g = in_array((int) $r->gender, [1, 2], true) ? (int) $r->gender : 0;

            $total += $n;
            $active += (int) $r->active_n;
            $genders[$g] += $n;
            $genderActive[$g] += (int) $r->active_n;
            $ages[$r->age_band] += $n;
            $cross[$g][$r->age_band] += $n;

            $area = $this->geoKey($r->area, self::AREAS);
            $reg = $this->geoKey($r->reg, self::REGIONS);
            $prov = $this->geoKey($r->province_id, self::PROVINCES);
            // stessa provincia spezzata su due codici: si somma per nome
            $provName = is_int($prov) ? self::PROVINCES[$prov] : $prov;

            $areas[$area] = ($areas[$area] ?? 0) + $n;
            $regions[$reg] = ($regions[$reg] ?? 0) + $n;
            $provinces[$provName] = ($provinces[$provName] ?? 0) + $n;
        }

        $genderRows = [];
        foreach (self::GENDERS as $id => $label) {
            if ($id === 0 && $genders[0] === 0) {
                continue;
            }

            $genderRows[] = [
                'id'        => $id,
                'label'     => $label,
                'count'     => $genders[$id],
                'pct'       => $this->pct($genders[$id], $total),
                'active'    => $targetId === null ? $genderActive[$id] : null,
                'activePct' => $targetId === null ? $this->pct($genderActive[$id], $genders[$id]) : null,
                // distribuzione per eta' interna al sesso
                'ages'      => $this->ageRows($cross[$id], $genders[$id], $total, $ages['nd']),
            ];
        }

        $provinceCounts = [];
        foreach (array_unique(array_values(self::PROVINCES)) as $name) {
            $provinceCounts[$name] = $provinces[$name] ?? 0;
        }
        foreach (['unclassified', 'missing'] as $extra) {
            if (!empty($provinces[$extra])) {
                $provinceCounts[$extra] = $provinces[$extra];
            }
        }

        return [
            'total'     => $total,
            'active'    => $targetId === null ? $active : null,
            'activePct' => $targetId === null ? $this->pct($active, $total) : null,
            'genders'   => $genderRows,
            'ages'      => $this->ageRows($ages, $total, $total, $ages['nd']),
            'areas'     => $this->geoRows($areas, self::AREAS, $total),
            'regions'   => $this->geoRows($regions, self::REGIONS, $total),
            'provinces' => $this->provinceRows($provinceCounts, $total),
        ];
    }

    private function pct(int $part, int $base): float
    {
        return $base > 0 ? round($part * 100 / $base, 2) : 0.0;
    }

    /** Codice valido => int; NULL => 'missing'; codice fuori elenco (es. 99) => 'unclassified'. */
    private function geoKey($value, array $labels)
    {
        if ($value === null || $value === '') {
            return 'missing';
        }

        return isset($labels[(int) $value]) ? (int) $value : 'unclassified';
    }

    private function ageRows(array $counts, int $base, int $total, int $missingTotal): array
    {
        $rows = [];
        foreach (self::AGE_BANDS as $key => $label) {
            if ($key === 'nd' && $missingTotal === 0) {
                continue;
            }

            $rows[] = [
                'id'       => $key,
                'label'    => $label,
                'count'    => $counts[$key],
                'pct'      => $this->pct($counts[$key], $base),
                'pctTotal' => $this->pct($counts[$key], $total),
            ];
        }

        return $rows;
    }

    private function geoRows(array $counts, array $labels, int $base): array
    {
        $rows = [];
        foreach ($labels as $id => $label) {
            $n = $counts[$id] ?? 0;
            $rows[] = ['id' => $id, 'label' => $label, 'count' => $n, 'pct' => $this->pct($n, $base)];
        }

        usort($rows, function ($a, $b) {
            return $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']);
        });

        return array_merge($rows, $this->extraGeoRows($counts, $base));
    }

    private function provinceRows(array $counts, int $base): array
    {
        $rows = [];
        foreach ($counts as $name => $n) {
            if ($name === 'unclassified' || $name === 'missing') {
                continue;
            }
            $rows[] = ['id' => $name, 'label' => $name, 'count' => $n, 'pct' => $this->pct($n, $base)];
        }

        usort($rows, function ($a, $b) {
            return $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']);
        });

        return array_merge($rows, $this->extraGeoRows($counts, $base));
    }

    /** Voci in coda: presenti solo se valorizzate. */
    private function extraGeoRows(array $counts, int $base): array
    {
        $rows = [];
        foreach (['unclassified' => 'Non classificato', 'missing' => 'Non indicato'] as $key => $label) {
            if (!empty($counts[$key])) {
                $rows[] = ['id' => $key, 'label' => $label, 'count' => $counts[$key], 'pct' => $this->pct($counts[$key], $base)];
            }
        }

        return $rows;
    }
}

<?php

namespace Tests\Unit;

use App\Services\CintExchange\CintGeoMap;
use App\Services\CintExchange\SurveyMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Matching Cint senza database: profili costruiti a mano, JSON nella forma del Feed.
 */
class CintSurveyMatcherTest extends TestCase
{
    const NOW = 1765800000; // riferimento fisso per l'intervallo inviti

    private function matcher(): SurveyMatcher
    {
        return new SurveyMatcher();
    }

    private function survey(array $qualifications = [], array $quotas = [], array $extra = []): array
    {
        return array_merge([
            'survey_id' => 1, 'is_live' => true, 'message_reason' => 'updated', 'total_remaining' => 50,
            'survey_qualifications' => $qualifications,
            'survey_quotas' => array_merge([['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 50, 'questions' => []]], $quotas),
        ], $extra);
    }

    private function q(int $id, array $precodes, string $op = 'OR'): array
    {
        return ['question_id' => $id, 'logical_operator' => $op, 'precodes' => array_map('strval', $precodes)];
    }

    private function quota(int $id, int $remaining, array $questions): array
    {
        return ['survey_quota_id' => $id, 'survey_quota_type' => 'Client', 'number_of_respondents' => $remaining, 'questions' => $questions];
    }

    private function p(string $uid, int $age, int $gender, $province, string $lastInvite = null): array
    {
        return ['uid' => $uid, 'age' => $age, 'gender' => $gender, 'province_id' => $province, 'last_invite' => $lastInvite];
    }

    private function simulate(array $survey, array $profiles, int $hours = 24): array
    {
        return $this->matcher()->evaluate($survey, $profiles, $hours, self::NOW);
    }

    // ---------------- mappa geografica ----------------

    public function test_geografia_derivata_dalla_provincia_con_anomalie_corrette()
    {
        // Campobasso: a DB reg = Sardegna, ma e' Molise (11) / Sud (5)
        $this->assertSame(['12423' => '5', '12429' => '11', '12425' => '19'], $this->flat(CintGeoMap::forProvince(20)));
        // Verbano-Cusio-Ossola: a DB reg/area 99, e' Piemonte / Nord-Ovest
        $this->assertSame(['12423' => '4', '12429' => '12', '12425' => '102'], $this->flat(CintGeoMap::forProvince(98)));
        // Bolzano e Trento separati
        $this->assertSame('13', CintGeoMap::forProvince(15)[12429]);
        $this->assertSame('14', CintGeoMap::forProvince(92)[12429]);
        $this->assertSame('3', CintGeoMap::forProvince(15)[12423]);
        // Fermo dentro la vecchia Ascoli Piceno di Cint
        $this->assertSame('5', CintGeoMap::forProvince(105)[12425]);
        // Sardegna: regione e Isole si', provincia Cint no (confini cambiati nel 2005)
        $this->assertSame(['12423' => '2', '12429' => '16', '12425' => null], $this->flat(CintGeoMap::forProvince(18)));
        // miste o sconosciute: nessun valore geografico
        foreach ([39, 104, null, '', 999] as $p) {
            $this->assertSame([12423 => null, 12429 => null, 12425 => null], CintGeoMap::forProvince($p), var_export($p, true));
        }
        $this->assertSame(['1', '3', '20'], CintGeoMap::unmappedPrecodes(12425, ['1', '2', '3', '20']));   // Agrigento, Ancona, Carbonia-Iglesias
        $this->assertSame([], CintGeoMap::unmappedPrecodes(12429, range(1, 21)));
        $this->assertCount(103, CintGeoMap::PROVINCES);
    }

    private function flat(array $geo): array
    {
        $out = [];
        foreach ($geo as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    // ---------------- campionabilita' ----------------

    public function test_campionabile_solo_con_le_cinque_qualificazioni()
    {
        $a = $this->matcher()->analyze($this->survey([$this->q(42, range(18, 40)), $this->q(43, [2]), $this->q(12423, [1, 4]), $this->q(12429, [9]), $this->q(12425, [55])]));
        $this->assertTrue($a['sampleable']);
        $this->assertSame([], $a['blockers']);
    }

    public function test_requisiti_non_supportati_o_ambigui_bloccano()
    {
        $cases = [
            'qualificazione non supportata' => [$this->survey([$this->q(42, [30]), $this->q(61076, [1])]), 'Qualificazione #61076: non supportata'],
            'operatore NOT'                 => [$this->survey([$this->q(43, [1], 'NOT')]), 'operatore logico "NOT" non gestito'],
            'operatore assente'             => [$this->survey([['question_id' => 43, 'precodes' => ['1']]]), 'operatore logico "assente" non gestito'],
            'senza valori'                  => [$this->survey([$this->q(43, [])]), 'nessun valore indicato'],
            'quota chiusa non supportata'   => [$this->survey([], [$this->quota(9, 0, [$this->q(61076, [1])])]), 'Quota #9 esaurita con condizioni non supportate'],
            'quota totale esaurita'         => [$this->survey([], [], ['survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 0]]]), 'Quota totale esaurita.'],
            'quota totale assente'          => [$this->survey([], [], ['survey_quotas' => []]), 'Quota totale assente nel Feed.'],
            'disattivato'                   => [$this->survey([], [], ['message_reason' => 'deactivated']), 'disattivato dal Feed'],
            'non live'                      => [$this->survey([], [], ['is_live' => false]), 'non è attivo'],
            'recontact'                     => [$this->survey([], [], ['recontact_count' => 3]), 'recontact'],
            'pids'                          => [$this->survey([], [], ['respondent_pids' => ['abc']]), 'recontact'],
            'nessuna disponibilita'         => [$this->survey([], [], ['total_remaining' => 0]), 'total_remaining = 0'],
        ];
        foreach ($cases as $name => list($survey, $expected)) {
            $a = $this->matcher()->analyze($survey);
            $this->assertFalse($a['sampleable'], $name);
            $this->assertStringContainsString($expected, implode(' | ', $a['blockers']), $name);
            $this->assertNull($this->simulate($survey, [$this->p('A', 30, 1, 53)])['result']['compatible'], $name . ': nessun calcolo');
        }
    }

    // ---------------- domande SEL (livello socio-economico) ----------------

    public function test_elenco_domande_sel()
    {
        $expected = array_merge(range(199411, 199414), range(200721, 200737));
        $this->assertSame($expected, SurveyMatcher::SEL_QUESTIONS);
        foreach ($expected as $id) {
            $this->assertTrue(SurveyMatcher::isSelQuestion($id), (string) $id);
            $this->assertTrue(SurveyMatcher::isSelQuestion((string) $id));
        }
        foreach ([199410, 199415, 200720, 200738, 42, 43, 12423, 12425, 12429, 61076, null, '', 'abc'] as $id) {
            $this->assertFalse(SurveyMatcher::isSelQuestion($id), var_export($id, true));
        }
    }

    public function test_sel_esclude_con_motivo_dedicato_ovunque_compaia()
    {
        $cases = [
            'qualificazione'               => $this->survey([$this->q(42, [30]), $this->q(199411, [1, 2])]),
            'quota aperta non limitante'   => $this->survey([], [$this->quota(7, 50, [$this->q(200725, [3])])]),
            'quota aperta limitante'       => $this->survey([], [$this->quota(7, 10, [$this->q(200737, [3])])]),
            'quota chiusa'                 => $this->survey([], [$this->quota(8, 0, [$this->q(43, [1]), $this->q(199414, [2])])]),
            'question_id come stringa'     => $this->survey([['question_id' => '200721', 'logical_operator' => 'OR', 'precodes' => [1]]]),
        ];
        foreach ($cases as $name => $survey) {
            $a = $this->matcher()->analyze($survey);
            $this->assertFalse($a['sampleable'], $name);
            $this->assertStringStartsWith('Richiede qualificazioni SEL (livello socio-economico) non supportate: QuestionID ', $a['blockers'][0], $name);
            $this->assertCount(1, $a['blockers'], $name . ': un solo motivo, senza doppioni generici ' . json_encode($a['blockers']));
            $this->assertNotEmpty($a['sel_questions'], $name);
            $this->assertNull($this->simulate($survey, [$this->p('A', 30, 1, 53)])['result']['compatible'], $name . ': nessun calcolo');
        }
    }

    public function test_sel_elenca_tutte_le_domande_trovate_in_ordine()
    {
        $a = $this->matcher()->analyze($this->survey(
            [$this->q(200730, [1]), $this->q(199412, [1])],
            [$this->quota(7, 50, [$this->q(200730, [2]), $this->q(199411, [1])])]
        ));

        $this->assertSame([199411, 199412, 200730], $a['sel_questions']);
        $this->assertStringContainsString('QuestionID 199411, 199412, 200730.', $a['blockers'][0]);
        $this->assertStringContainsString('Cint termina i rispondenti senza dati SEL', $a['blockers'][0]);
    }

    public function test_sel_insieme_ad_altri_problemi_li_mostra_tutti()
    {
        $a = $this->matcher()->analyze($this->survey(
            [$this->q(199413, [1]), $this->q(61076, [1])],
            [$this->quota(9, 0, [$this->q(61076, [1]), $this->q(200722, [1])])],
            ['is_live' => false]
        ));
        $all = implode(' | ', $a['blockers']);

        $this->assertStringStartsWith('Richiede qualificazioni SEL', $a['blockers'][0]);
        $this->assertStringContainsString('Qualificazione #61076: non supportata', $all);
        $this->assertStringContainsString('Quota #9 esaurita con condizioni non supportate', $all, 'altre condizioni non supportate nella stessa quota');
        $this->assertStringContainsString('non è attivo', $all);
        $this->assertStringNotContainsString('SEL #199413', $all);
    }

    public function test_senza_sel_le_altre_qualificazioni_non_cambiano()
    {
        $survey = $this->survey(
            [$this->q(42, [30, 31]), $this->q(43, [1]), $this->q(12429, [11])],
            [$this->quota(7, 50, [$this->q(61076, [1])])]
        );
        $a = $this->matcher()->analyze($survey);

        $this->assertTrue($a['sampleable']);
        $this->assertSame([], $a['sel_questions']);
        $this->assertSame([], $a['blockers']);
        $this->assertStringContainsString('Quota #7 aperta con condizioni non supportate ma disponibilità non inferiore al totale', implode(' | ', $a['warnings']));

        // domande vicine agli intervalli SEL restano "non supportate" generiche
        $a = $this->matcher()->analyze($this->survey([$this->q(199415, [1])]));
        $this->assertSame(['Qualificazione #199415: non supportata'], $a['blockers']);
        $this->assertSame([], $a['sel_questions']);
    }
    public function test_avvisi_non_bloccanti()
    {
        $a = $this->matcher()->analyze($this->survey(
            [$this->q(12425, [1, 55])],                                        // Agrigento senza corrispondenza
            [$this->quota(7, 50, [$this->q(61076, [1])])],                    // quota aperta non supportata ma non limitante (50 su 50)
            ['collects_pii' => true, 'survey_group_ids' => [123]]
        ));
        $this->assertTrue($a['sampleable']);
        $all = implode(' | ', $a['warnings']);
        $this->assertStringContainsString('1 valori senza corrispondenza esatta nel panel (1)', $all);
        $this->assertStringContainsString('Quota #7 aperta con condizioni non supportate ma disponibilità non inferiore al totale', $all);
        $this->assertStringContainsString('dati personali', $all);
        $this->assertStringNotContainsString('survey group', $all, 'controllo dei survey group ora attivo: nessun avviso');
    }

    public function test_sottoquota_non_verificabile_rilevante_blocca()
    {
        // residuo 10 su 50: vincolo rilevante che non sappiamo verificare => non campionabile in automatico
        $a = $this->matcher()->analyze($this->survey([], [$this->quota(7, 10, [$this->q(61076, [1])])]));
        $this->assertFalse($a['sampleable']);
        $this->assertStringContainsString('Quota #7 aperta con condizioni non supportate (disponibilità 10 su 50)', implode(' ', $a['blockers']));

        // quota aperta senza condizioni: vale per tutti, verificabile, nessun blocco
        $this->assertTrue($this->matcher()->analyze($this->survey([], [$this->quota(8, 10, [])]))['sampleable']);
        $this->assertTrue($this->matcher()->openQuotas($this->survey([], [$this->quota(8, 10, [])]))[0]['supported']);
    }

    // ---------------- matching ----------------

    public function test_eta_effettiva_minimo_18_e_fasce_non_contigue()
    {
        $profiles = [$this->p('17', 17, 1, 53), $this->p('20', 20, 1, 53), $this->p('27', 27, 1, 53), $this->p('32', 32, 1, 53), $this->p('40', 40, 1, 53)];
        $r = $this->simulate($this->survey([$this->q(42, array_merge(range(16, 24), range(30, 34)))]), $profiles)['result'];
        $this->assertSame(4, $r['base']);                 // il 17enne non entra mai
        $this->assertSame(2, $r['compatible']);           // 20 e 32: 27 e 40 fuori dalle fasce
        $this->assertSame([['question_id' => 42, 'label' => 'Età (42)', 'count' => 2]], $r['failed_by_question']);

        $this->assertSame(0, $this->simulate($this->survey([$this->q(42, [16, 17])]), $profiles)['result']['compatible']);
    }

    public function test_sesso_e_and_su_valore_singolo()
    {
        $profiles = [$this->p('U', 30, 1, 53), $this->p('D', 30, 2, 53), $this->p('X', 30, 0, 53)];
        $this->assertSame(1, $this->simulate($this->survey([$this->q(43, [2])]), $profiles)['result']['compatible']);
        $this->assertSame(2, $this->simulate($this->survey([$this->q(43, [1, 2])]), $profiles)['result']['compatible']); // sesso ignoto escluso
        $this->assertSame(1, $this->simulate($this->survey([$this->q(43, [1], 'AND')]), $profiles)['result']['compatible']);
        $this->assertSame(0, $this->simulate($this->survey([$this->q(43, [1, 2], 'AND')]), $profiles)['result']['compatible']); // impossibile
        $this->assertSame(3, $this->simulate($this->survey([]), $profiles)['result']['compatible']); // nessun requisito
    }

    public function test_anomalie_geografiche_nel_matching()
    {
        $profiles = [
            $this->p('campobasso', 40, 1, 20), $this->p('vco', 40, 1, 98), $this->p('bolzano', 40, 1, 15), $this->p('trento', 40, 1, 92),
            $this->p('cagliari', 40, 1, 18), $this->p('mista', 40, 1, 39), $this->p('altro', 40, 1, 104), $this->p('senza', 40, 1, null),
        ];
        $ids = function (array $survey) use ($profiles) {
            $out = [];
            foreach ($profiles as $p) {
                if ($this->simulate($survey, [$p])['result']['compatible'] === 1) {
                    $out[] = $p['uid'];
                }
            }

            return $out;
        };

        $this->assertSame(['campobasso'], $ids($this->survey([$this->q(12429, [11])])));               // Molise
        $this->assertSame(['cagliari'], $ids($this->survey([$this->q(12429, [16])])));                 // Sardegna senza Campobasso
        $this->assertSame(['cagliari'], $ids($this->survey([$this->q(12423, [2])])));                  // Isole
        $this->assertSame(['campobasso'], $ids($this->survey([$this->q(12423, [5])])));                // Sud
        $this->assertSame(['vco'], $ids($this->survey([$this->q(12429, [12])])));                      // Piemonte
        $this->assertSame(['bolzano'], $ids($this->survey([$this->q(12429, [13])])));
        $this->assertSame(['trento'], $ids($this->survey([$this->q(12429, [14])])));
        $this->assertSame(['bolzano', 'trento'], $ids($this->survey([$this->q(12423, [3])])));          // Nord-Est
        $this->assertSame([], $ids($this->survey([$this->q(12425, [17])])));                           // Cagliari Cint: provincia non esatta
        // tutta Italia per macroarea: chi non ha geografia verificabile resta fuori
        $this->assertSame(['campobasso', 'vco', 'bolzano', 'trento', 'cagliari'], $ids($this->survey([$this->q(12423, [1, 2, 3, 4, 5])])));
        // nessun requisito geografico: tutti selezionabili
        $this->assertCount(8, $ids($this->survey([$this->q(42, [40])])));

        $r = $this->simulate($this->survey([$this->q(12423, [1, 2, 3, 4, 5])]), $profiles)['result'];
        $this->assertSame(3, $r['geo_unverifiable']);
    }

    public function test_quote_chiuse_escludono_chi_vi_ricade_anche_se_non_verificabile()
    {
        $profiles = [$this->p('donna_milano', 30, 2, 53), $this->p('uomo_milano', 30, 1, 53), $this->p('donna_altro', 30, 2, 104), $this->p('uomo_altro', 30, 1, 104)];
        $survey = $this->survey([$this->q(43, [1, 2])], [
            $this->quota(10, 0, [$this->q(43, [2]), $this->q(12423, [4])]),   // donne del Nord-Ovest: chiusa
            $this->quota(11, 5, [$this->q(43, [1])]),                         // uomini: aperta, non esclude
        ]);
        $r = $this->simulate($survey, $profiles)['result'];
        // donna_milano ricade nella quota chiusa; donna_altro non e' verificabile (potrebbe essere Monza): esclusa
        // uomo_altro: la condizione sul sesso lo esclude con certezza dalla quota, resta compatibile
        $this->assertSame(2, $r['excluded_by_quota']);
        $this->assertSame(2, $r['compatible']);
    }

    public function test_intervallo_minimo_dall_ultimo_invito()
    {
        $profiles = [
            $this->p('mai', 30, 1, 53),
            $this->p('2h', 30, 1, 53, gmdate('Y-m-d H:i:s', self::NOW - 2 * 3600)),
            $this->p('30h', 30, 1, 53, gmdate('Y-m-d H:i:s', self::NOW - 30 * 3600)),
        ];
        $r = $this->simulate($this->survey(), $profiles, 24)['result'];
        $this->assertSame([3, 1, 2, 1], [$r['compatible'], $r['excluded_by_frequency'], $r['invitable'], $r['never_invited']]);

        $r = $this->simulate($this->survey(), $profiles, 48)['result'];
        $this->assertSame([2, 1], [$r['excluded_by_frequency'], $r['invitable']]);

        $r = $this->simulate($this->survey(), $profiles, 0)['result'];
        $this->assertSame([0, 3], [$r['excluded_by_frequency'], $r['invitable']]);

        $this->assertSame(720, $this->simulate($this->survey(), $profiles, 99999)['result']['interval_hours']); // limite massimo
    }

    public function test_json_reale_anonimizzato()
    {
        $survey = json_decode(file_get_contents(__DIR__ . '/../fixtures/cintExchange/survey_feed_anonimo.json'), true);
        $a = $this->matcher()->analyze($survey);
        $this->assertTrue($a['sampleable'], implode(' | ', $a['blockers']));   // eta', sesso, macroarea; quote tutte aperte
        $this->assertSame([], $a['closed_quotas']);

        $profiles = [
            $this->p('ok', 25, 1, 64),        // uomo, Marche -> Centro (1)
            $this->p('ne', 25, 1, 59),        // uomo, Veneto -> Nord-Est (3)
            $this->p('no', 25, 1, 53),        // Lombardia -> Nord-Ovest: escluso
            $this->p('donna', 25, 2, 64),     // donna: esclusa
            $this->p('vecchio', 40, 1, 64),   // 40 anni: escluso (18-34)
        ];
        $r = $this->simulate($survey, $profiles)['result'];
        $this->assertSame(2, $r['compatible']);
    }
}

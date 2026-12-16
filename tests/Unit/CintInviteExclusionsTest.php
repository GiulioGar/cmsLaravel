<?php

namespace Tests\Unit;

use App\Services\CintExchange\InviteExclusions;
use App\Services\CintExchange\SurveyMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Esclusioni per storico inviti costruite da array (nessun database).
 */
class CintInviteExclusionsTest extends TestCase
{
    const NOW = 1797000000;

    private function hoursAgo(float $hoursAgo): string
    {
        return gmdate('Y-m-d H:i:s', (int) (self::NOW - $hoursAgo * 3600));
    }

    private function ex(array $o = [], int $interval = 4, int $max = 2): InviteExclusions
    {
        return new InviteExclusions(
            $o['lastSent'] ?? [], $o['sent24'] ?? [], $o['reserved'] ?? [], $o['surveyUsers'] ?? [], $o['surveyGroups'] ?? [],
            $interval, $max, self::NOW
        );
    }

    public function test_senza_storico_ammessi()
    {
        $ex = $this->ex();
        $this->assertNull($ex->reason('U1', null, $ex->forSurvey(100)));
        $this->assertNull($ex->lastContact('U1', null));
        $this->assertTrue($ex->historyAvailable());
    }

    public function test_intervallo_sulla_data_piu_recente_tra_cms_e_cint()
    {
        $ex = $this->ex(['lastSent' => ['U2' => self::NOW - 2 * 3600, 'U3' => self::NOW - 10 * 3600]]);
        $s = $ex->forSurvey(100);

        // solo t_user_invites
        $this->assertSame(InviteExclusions::INTERVAL, $ex->reason('U1', $this->hoursAgo(3), $s));
        $this->assertNull($ex->reason('U1', $this->hoursAgo(5), $s));
        // solo Cint
        $this->assertSame(InviteExclusions::INTERVAL, $ex->reason('U2', null, $s));
        // il piu' recente vince: CMS 10 h fa, Cint 2 h fa => escluso
        $this->assertSame(InviteExclusions::INTERVAL, $ex->reason('U2', $this->hoursAgo(10), $s));
        // Cint 10 h fa, CMS 1 h fa => escluso
        $this->assertSame(InviteExclusions::INTERVAL, $ex->reason('U3', $this->hoursAgo(1), $s));
        $this->assertNull($ex->reason('U3', $this->hoursAgo(6), $s));
        $this->assertSame(self::NOW - 2 * 3600, $ex->lastContact('U2', $this->hoursAgo(10)));

        // intervallo 0: nessuna esclusione per frequenza
        $this->assertNull($this->ex(['lastSent' => ['U2' => self::NOW - 60]], 0)->reason('U2', null, $s));
    }

    public function test_limite_inviti_cint_nelle_24_ore()
    {
        $ex = $this->ex(['sent24' => ['U1' => 1, 'U2' => 2, 'U3' => 5]], 0);
        $s = $ex->forSurvey(100);
        $this->assertNull($ex->reason('U1', null, $s));
        $this->assertSame(InviteExclusions::DAILY_LIMIT, $ex->reason('U2', null, $s));
        $this->assertSame(InviteExclusions::DAILY_LIMIT, $ex->reason('U3', null, $s));

        $ex3 = $this->ex(['sent24' => ['U2' => 2]], 0, 3);
        $this->assertNull($ex3->reason('U2', null, $ex3->forSurvey(100)), 'limite configurabile');
    }

    public function test_stessa_survey_e_survey_group_anche_storici()
    {
        $ex = $this->ex([
            'surveyUsers'  => [100 => ['U1' => true], 200 => ['U2' => true], 300 => ['U3' => true], 400 => ['U4' => true]],
            // 200 e 100 nel gruppo 7 (storico); 300 nel gruppo 9; 400 in nessun gruppo
            'surveyGroups' => [100 => [7], 200 => [7], 300 => [9]],
        ], 0);

        $s = $ex->forSurvey(100);
        $this->assertSame(InviteExclusions::SAME_SURVEY, $ex->reason('U1', null, $s));
        $this->assertSame(InviteExclusions::SURVEY_GROUP, $ex->reason('U2', null, $s));
        $this->assertNull($ex->reason('U3', null, $s));
        $this->assertNull($ex->reason('U4', null, $s));

        // gruppo indicato solo dal Feed attuale (9) + storico (7): una survey in piu' gruppi
        $s2 = $ex->forSurvey(100, [9]);
        $this->assertEqualsCanonicalizing([7, 9], $s2['groups']);
        $this->assertSame(InviteExclusions::SURVEY_GROUP, $ex->reason('U3', null, $s2));

        // survey nuova senza gruppi: nessun legame
        $this->assertNull($ex->reason('U2', null, $ex->forSurvey(500)));
    }

    public function test_prenotazioni_attive_ordine_dei_motivi_e_maiuscole()
    {
        $ex = $this->ex([
            'reserved'    => ['u1' => true],
            'surveyUsers' => [100 => ['U1' => true, 'U2' => true]],
            'sent24'      => ['U2' => 3],
            'lastSent'    => ['U2' => self::NOW - 60],
        ]);
        $s = $ex->forSurvey(100);
        $this->assertSame(InviteExclusions::RESERVED, $ex->reason('U1', null, $s), 'riservato prevale; user_id senza distinzione di maiuscole');
        $this->assertSame(InviteExclusions::SAME_SURVEY, $ex->reason('u2', null, $s), 'stessa survey prima di limite 24 h e intervallo');
    }

    public function test_evaluate_conta_un_motivo_per_iscritto()
    {
        $survey = [
            'survey_id' => 100, 'is_live' => true, 'total_remaining' => 10, 'survey_group_ids' => [7],
            'survey_qualifications' => [['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['1']]],
            'survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 10, 'questions' => null]],
        ];
        $p = function ($uid, $legacy = null) {
            return ['uid' => $uid, 'age' => 30, 'gender' => 1, 'province_id' => 53, 'last_invite' => $legacy];
        };
        $profiles = [
            $p('RES'), $p('SAME'), $p('GRP'), $p('DAY'), $p('INT', $this->hoursAgo(1)), $p('OLD', $this->hoursAgo(48)), $p('NEW'),
            ['uid' => 'F', 'age' => 30, 'gender' => 2, 'province_id' => 53, 'last_invite' => null], // non compatibile
        ];
        $ex = $this->ex([
            'reserved'     => ['RES' => true],
            'surveyUsers'  => [100 => ['SAME' => true], 200 => ['GRP' => true]],
            'surveyGroups' => [200 => [7]],
            'sent24'       => ['DAY' => 2],
            'lastSent'     => ['DAY' => self::NOW - 20 * 3600],
        ]);

        $r = (new SurveyMatcher())->evaluate($survey, $profiles, 4, self::NOW, $ex)['result'];
        $this->assertSame(7, $r['compatible']);
        $this->assertSame([1, 1, 1, 1, 1], [$r['excluded_reserved'], $r['excluded_same_survey'], $r['excluded_survey_group'], $r['excluded_by_daily_limit'], $r['excluded_by_frequency']]);
        $this->assertSame(5, $r['excluded_total']);
        $this->assertSame(2, $r['invitable'], 'OLD e NEW');
        $this->assertSame(4, $r['never_invited'], 'RES, SAME, GRP, NEW: nessun invito confermato registrato');
        $this->assertSame(2, $r['max_invites_24h']);
        $this->assertSame(1, $r['survey_groups']);
        $this->assertSame(['reserved', 'same_survey', 'survey_group', 'daily_limit', 'interval'], array_column($r['exclusions'], 'key'));

        // senza storico Cint: intervallo predefinito 4 ore solo su t_user_invites
        $r = (new SurveyMatcher())->evaluate($survey, $profiles, 4, self::NOW)['result'];
        $this->assertSame([1, 6], [$r['excluded_total'], $r['invitable']]);
        $this->assertSame(SurveyMatcher::DEFAULT_INTERVAL_HOURS, 4);
    }
}

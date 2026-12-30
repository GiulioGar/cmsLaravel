<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Situazione di un utente nella pagina Controllo Qualita': cosa si sa di lui dalle ALTRE ricerche.
 *
 * E' un riassunto di fatti, non un voto: l'intervista che si sta guardando non e' mai compresa.
 */
class UserStandingService
{
    const ACTIVE  = 1;
    const BANNED  = 8;
    const DELETED = 9;

    /**
     * @param iterable $users righe di t_user_info con user_id, active e reg_date
     *
     * @return array uid => fatti + 'status'
     */
    public function forSurvey($users, string $prj, string $sid): array
    {
        $facts = [];
        foreach ($users as $user) {
            $facts[(string) $user->user_id] = self::blank((int) $user->active, (string) $user->reg_date);
        }
        if (!$facts) {
            return [];
        }
        $add = function ($rows, callable $fill) use (&$facts) {
            foreach ($rows as $row) {
                if (isset($facts[$row->uid])) {
                    $fill($facts[$row->uid], $row);
                }
            }
        };
        $elsewhere = function ($q) use ($prj, $sid) {
            $q->where('prj', '!=', $prj)->orWhere('sid', '!=', $sid);
        };

        // Query separate: fra queste tabelle le collation non coincidono e un JOIN perderebbe gli indici
        foreach (array_chunk(array_map('strval', array_keys($facts)), 500) as $uids) {
            $add(
                DB::table('t_user_quality')->whereIn('uid', $uids)->where($elsewhere)->whereNotNull('quality_score')
                    ->selectRaw("uid, COUNT(*) AS n, AVG(quality_score) AS avg_score, SUM(quality_tier = 'anomala') AS bad")->groupBy('uid')->get(),
                function (&$f, $row) {
                    $f['count']     = (int) $row->n;
                    $f['average']   = (int) round($row->avg_score);
                    $f['anomalous'] = (int) $row->bad;
                }
            );
            $add(DB::table('t_quality_malus')->whereIn('uid', $uids)->selectRaw('uid, COUNT(*) AS n')->groupBy('uid')->get(), function (&$f, $row) {
                $f['malus'] = (int) $row->n;
            });
            $add(DB::table('t_panel_similar')->whereIn('uid', $uids)->where($elsewhere)->selectRaw('uid, COUNT(*) AS n')->groupBy('uid')->get(), function (&$f, $row) {
                $f['similar'] = (int) $row->n;
            });
            $add(
                DB::table('t_interview_quality_flag')->whereIn('uid', $uids)->where('is_active', 1)->where($elsewhere)
                    ->selectRaw('uid, COUNT(*) AS n')->groupBy('uid')->get(),
                function (&$f, $row) {
                    $f['flagged'] = (int) $row->n;
                }
            );
        }
        // t_user_history non ha indice su user_id: una sola lettura per tutti
        $add(DB::table('t_user_history')->where('event_type', 'AMMONITO DUPLICATI')->distinct()->get(['user_id as uid']), function (&$f) {
            $f['warned'] = 1;
        });

        return array_map(function ($f) {
            return $f + ['status' => self::status($f)];
        }, $facts);
    }

    public static function blank(int $active, string $registered = ''): array
    {
        return [
            'active' => $active, 'registered' => preg_match('/^\d{4}-\d{2}/', $registered) ? substr($registered, 0, 10) : null,
            'count' => 0, 'average' => null, 'anomalous' => 0, 'malus' => 0, 'similar' => 0, 'flagged' => 0, 'warned' => 0,
        ];
    }

    /** Vale la prima situazione che si verifica, dalla piu' grave. */
    public static function status(array $f): string
    {
        if ($f['active'] === self::BANNED) {
            return 'bannato';
        }
        if ($f['active'] === self::DELETED) {
            return 'eliminato';
        }
        if ($f['malus'] || $f['warned']) {
            return 'ammonito';
        }
        if ($f['similar'] || $f['flagged'] || $f['anomalous']) {
            return 'precedenti';
        }
        if ($f['active'] !== self::ACTIVE) {
            return 'inattivo';
        }
        if (!$f['count']) {
            return 'nuovo';
        }
        if ($f['average'] < InterviewScoreService::REGULAR_MIN) {
            return 'seguire';
        }

        return $f['count'] >= 2 ? 'affidabile' : 'regolare';
    }
}

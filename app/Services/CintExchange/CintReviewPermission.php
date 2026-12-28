<?php

namespace App\Services\CintExchange;

use App\Models\User;

/**
 * Chi puo' chiudere le verifiche Cint: operatori di t_users con uno dei ruoli in cint_exchange.review_close_roles.
 * Il ruolo si rilegge dal database a ogni richiesta (in sessione c'e' solo l'ID): un ruolo tolto o un utente eliminato
 * valgono subito. Nessun ruolo configurato = nessuno autorizzato.
 */
class CintReviewPermission
{
    /**
     * @param mixed $sessionUser session('user'): ID di t_users
     * @return int|null ID dell'operatore autorizzato, null altrimenti
     */
    public function operatorId($sessionUser): ?int
    {
        $id = is_object($sessionUser) ? ($sessionUser->id ?? null) : $sessionUser;
        if (!is_numeric($id) || (int) $id < 1) {
            return null;
        }
        $allowed = self::roles(config('cint_exchange.review_close_roles'));
        $user = $allowed ? User::query()->whereKey((int) $id)->first(['id', 'roles']) : null;

        return $user && array_intersect(self::roles($user->roles), $allowed) ? (int) $user->id : null;
    }

    private static function roles($value): array
    {
        return array_values(array_filter(array_map(function ($r) {
            return strtolower(trim($r));
        }, explode(',', (string) $value)), 'strlen'));
    }
}

<?php

namespace App\Services\CintExchange;

use Carbon\Carbon;
use DateTimeZone;

/**
 * Convenzione temporale di Cint Exchange.
 *
 * - Le colonne DATETIME Cint (cint_sample_batches, cint_exchange_invites) e i confronti sullo storico usano UTC, come
 *   Laravel (config app.timezone = UTC), indipendentemente dal fuso di PHP o della sessione MySQL: nelle query
 *   non si usa mai NOW() (in locale MySQL e' in ora italiana), ma valori calcolati qui e passati come parametri.
 * - t_user_invites.updated_at (DATETIME) e' scritto dal Campionamento tradizionale con now() di Laravel:
 *   anch'esso UTC, quindi si interpreta come tale.
 * - All'operatore gli orari si mostrano in Europe/Rome, con l'ora legale gestita da PHP.
 */
class CintClock
{
    const STORAGE_TZ = 'UTC';
    const DISPLAY_TZ = 'Europe/Rome';
    const SQL = 'Y-m-d H:i:s';

    /** Istante in formato SQL UTC (default: adesso). */
    public static function sql(int $timestamp = null): string
    {
        return gmdate(self::SQL, $timestamp ?? time());
    }

    /** Timestamp Unix di un DATETIME memorizzato in UTC, null se vuoto o non valido. */
    public static function timestamp($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return (new \DateTime((string) $value, new DateTimeZone(self::STORAGE_TZ)))->getTimestamp();
        } catch (\Exception $e) {
            return null;
        }
    }

    /** DATETIME UTC (stringa, Carbon o timestamp) formattato in ora italiana; '' se vuoto. */
    public static function display($value, string $format = 'd/m/Y H:i'): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_int($value)) {
            $date = Carbon::createFromTimestamp($value, self::STORAGE_TZ);
        } elseif ($value instanceof \DateTimeInterface) {
            $date = Carbon::instance($value);
        } else {
            $date = Carbon::parse((string) $value, self::STORAGE_TZ);
        }

        return $date->setTimezone(self::DISPLAY_TZ)->format($format);
    }
}

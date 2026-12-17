<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cint Exchange: stato dell'accredito Bytes per invito (CintRewardService).
 *
 * - credit_status TINYINT UNSIGNED NOT NULL DEFAULT 0: 0 non accreditato, 1 in elaborazione,
 *   2 accreditato, 3 da verificare (esito incerto: nessun nuovo accredito automatico)
 * - credit_started_at DATETIME NULL: acquisizione dell'invito (UTC, CintClock)
 * - credited_at DATETIME NULL: accredito completato (UTC)
 * - history_id INT NULL UNIQUE: riga di t_user_history dell'accredito (t_user_history.id e' INT)
 * - indice (credit_status, credit_started_at): inviti rimasti "in elaborazione"
 *
 * In produzione le colonne sono state aggiunte a mano il 17/12/2026 (i nomi degli indici possono
 * essere diversi): se le colonne esistono gia' tutte la migration non fa nulla; se ne esiste solo
 * una parte si ferma senza modificare niente. t_user_info e t_user_history non vengono toccate.
 */
class AddCreditColumnsToCintExchangeInvites extends Migration
{
    const TABLE = 'cint_exchange_invites';
    const COLUMNS = ['credit_status', 'credit_started_at', 'credited_at', 'history_id'];

    public function up()
    {
        $present = array_values(array_filter(self::COLUMNS, function ($c) {
            return Schema::hasColumn(self::TABLE, $c);
        }));
        if (count($present) === count(self::COLUMNS)) {
            return;
        }
        if ($present) {
            throw new RuntimeException('cint_exchange_invites ha solo una parte delle colonne di accredito (' . implode(', ', $present)
                . '): nessuna modifica eseguita, verificare a mano.');
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedTinyInteger('credit_status')->default(0)->after('outcome_at');
            $table->dateTime('credit_started_at')->nullable()->after('credit_status');
            $table->dateTime('credited_at')->nullable()->after('credit_started_at');
            $table->integer('history_id')->nullable()->after('credited_at');

            $table->unique('history_id', 'cx_invites_history');
            $table->index(['credit_status', 'credit_started_at'], 'cx_invites_credit_status');
        });
    }

    public function down()
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropUnique('cx_invites_history');
            $table->dropIndex('cx_invites_credit_status');
            $table->dropColumn(self::COLUMNS);
        });
    }
}

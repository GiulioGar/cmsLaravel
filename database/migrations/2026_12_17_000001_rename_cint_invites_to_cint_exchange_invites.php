<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Cint Exchange: allinea gli schemi locali creati con la prima versione di
 * 2026_12_16_000001_create_cint_sample_tables, che chiamava cint_invites la tabella degli inviti.
 *
 * In millebytesdb il nome cint_invites appartiene alla VECCHIA integrazione Cint (member_id,
 * project_id, survey_url...): quella tabella non viene mai rinominata, modificata o cancellata.
 *
 * - nessuna cint_invites, oppure cint_invites legacy          -> nessuna azione
 * - cint_invites con la struttura Cint Exchange               -> RENAME in cint_exchange_invites
 *   (indici e FK cx_invites_* restano invariati)
 * - cint_invites Exchange e cint_exchange_invites insieme,
 *   oppure cint_invites con struttura non riconosciuta       -> eccezione, da risolvere a mano
 *
 * In produzione le tabelle si creano con lo SQL manuale, che registra anche questa migration.
 */
class RenameCintInvitesToCintExchangeInvites extends Migration
{
    const OLD_TABLE = 'cint_invites';
    const NEW_TABLE = 'cint_exchange_invites';

    /** colonne della tabella inviti Cint Exchange (ordine indifferente) */
    const EXCHANGE_COLUMNS = ['id', 'batch_id', 'survey_id', 'user_id', 'created_at', 'sent_at', 'outcome', 'outcome_at'];

    /** colonne che identificano la tabella della vecchia integrazione */
    const LEGACY_COLUMNS = ['member_id', 'project_id', 'survey_url'];

    public function up()
    {
        if (!Schema::hasTable(self::OLD_TABLE)) {
            return;
        }

        $kind = self::classify(Schema::getColumnListing(self::OLD_TABLE));
        if ($kind === 'legacy') {
            return;
        }
        if ($kind !== 'exchange') {
            throw new RuntimeException('cint_invites ha una struttura non riconosciuta: nessuna modifica eseguita, verificare a mano.');
        }
        if (Schema::hasTable(self::NEW_TABLE)) {
            throw new RuntimeException('Esistono sia cint_invites (Cint Exchange) sia cint_exchange_invites: nessuna modifica eseguita, verificare a mano.');
        }

        Schema::rename(self::OLD_TABLE, self::NEW_TABLE);
    }

    public function down()
    {
        // Volutamente vuota: riportare il nome a cint_invites ricreerebbe il conflitto con la
        // tabella della vecchia integrazione.
    }

    /** @return string exchange | legacy | unknown */
    public static function classify(array $columns): string
    {
        $columns = array_map('strtolower', $columns);
        if (count(array_intersect(self::LEGACY_COLUMNS, $columns)) === count(self::LEGACY_COLUMNS)) {
            return 'legacy';
        }
        $sorted = $columns;
        $expected = self::EXCHANGE_COLUMNS;
        sort($sorted);
        sort($expected);

        return $sorted === $expected ? 'exchange' : 'unknown';
    }
}

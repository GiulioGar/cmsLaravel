<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cint Exchange: campioni multipli (tranche) e inviti.
 *
 * - cint_sample_batches: un campione con piu' opportunita'. Stati: 1 preparato (prenotazione fino a
 *   expires_at), 2 esportato (CSV o Copia, non scade), 3 inviato (conferma manuale unica),
 *   8 annullato, 9 scaduto. Date distinte: created_at (preparazione), exported_at, sent_at.
 * - cint_sample_batch_surveys: una riga per (batch, survey) con i valori economici originali
 *   (RPI, RPC, valuta, LOI, conversione) e l'incentivo concordato (cambio, percentuale, Bytes).
 * - cint_exchange_invites: un iscritto assegnato a una survey dentro un batch. sent_at NULL = prenotato.
 *   Le prenotazioni annullate o scadute si cancellano; gli inviti inviati non si cancellano.
 *   UNIQUE (survey_id, user_id): nessun reinvito alla stessa survey.
 *   UNIQUE (batch_id, user_id): un solo sondaggio per iscritto nello stesso batch.
 * - cint_survey_groups: associazioni survey -> survey group dei sondaggi usati; solo aggiunte,
 *   mai cancellate (storico per l'anti-duplicato per gruppo).
 *
 * user_id con lo stesso charset/collation di t_user_info.user_id (latin1_swedish_ci) per i JOIN
 * sull'anagrafica. Nessuna FK verso tabelle esistenti; nessuna modifica alle tabelle esistenti.
 *
 * 17/12/2026: la tabella degli inviti si chiama cint_exchange_invites. Il nome cint_invites e' gia'
 * occupato in millebytesdb dalla vecchia integrazione Cint (MyISAM, id varchar(999)), da non toccare.
 * Gli schemi locali creati con la versione precedente di questa migration vengono allineati da
 * 2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites.
 */
class CreateCintSampleTables extends Migration
{
    public function up()
    {
        Schema::create('cint_sample_batches', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->increments('id');
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedSmallInteger('interval_hours')->default(4);
            $table->unsignedTinyInteger('max_invites_24h')->default(2);
            $table->dateTime('expires_at');
            $table->unsignedInteger('invites_count')->default(0);
            $table->unsignedSmallInteger('surveys_count')->default(0);
            $table->integer('created_by')->nullable();
            $table->dateTime('exported_at')->nullable();
            $table->unsignedSmallInteger('export_count')->default(0);
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();

            $table->index(['status', 'expires_at'], 'cx_batches_status_exp');
        });

        Schema::create('cint_sample_batch_surveys', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->unsignedInteger('batch_id');
            $table->unsignedBigInteger('survey_id');
            // valori originali Cint al momento della preparazione (il Feed conserva solo lo stato corrente)
            $table->decimal('revenue_per_interview', 16, 9);
            $table->decimal('revenue_per_click', 16, 9)->nullable();
            $table->char('currency_code', 3);
            $table->decimal('length_of_interview', 8, 2)->nullable();
            $table->decimal('conversion', 8, 6)->nullable();       // frazione, come nel Feed
            // incentivo concordato: euro = valuta originale * eur_exchange_rate
            $table->decimal('eur_exchange_rate', 12, 6);
            $table->decimal('incentive_percent', 5, 2);
            $table->unsignedSmallInteger('incentive_bytes');

            $table->primary(['batch_id', 'survey_id']);
            $table->index('survey_id', 'cx_batch_surveys_survey');

            $table->foreign('batch_id', 'cx_batch_surveys_batch_fk')
                ->references('id')->on('cint_sample_batches')
                ->onDelete('restrict')->onUpdate('restrict');
        });

        Schema::create('cint_exchange_invites', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->bigIncrements('id');
            $table->unsignedInteger('batch_id');
            $table->unsignedBigInteger('survey_id');
            $table->string('user_id', 10)->charset('latin1')->collation('latin1_swedish_ci');
            $table->dateTime('created_at');
            $table->dateTime('sent_at')->nullable();
            $table->unsignedTinyInteger('outcome')->nullable();
            $table->dateTime('outcome_at')->nullable();

            $table->unique(['survey_id', 'user_id'], 'cx_invites_survey_user');
            $table->unique(['batch_id', 'user_id'], 'cx_invites_batch_user');
            $table->index(['sent_at', 'user_id'], 'cx_invites_sent_user');
            $table->index(['user_id', 'sent_at'], 'cx_invites_user_sent');

            $table->foreign('batch_id', 'cx_invites_batch_fk')
                ->references('id')->on('cint_sample_batches')
                ->onDelete('restrict')->onUpdate('restrict');
        });

        Schema::create('cint_survey_groups', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->unsignedBigInteger('survey_group_id');
            $table->unsignedBigInteger('survey_id');

            $table->primary(['survey_group_id', 'survey_id']);
            $table->index('survey_id', 'cx_groups_survey');
        });
    }

    public function down()
    {
        Schema::dropIfExists('cint_survey_groups');
        Schema::dropIfExists('cint_exchange_invites');
        Schema::dropIfExists('cint_sample_batch_surveys');
        Schema::dropIfExists('cint_sample_batches');
    }
}

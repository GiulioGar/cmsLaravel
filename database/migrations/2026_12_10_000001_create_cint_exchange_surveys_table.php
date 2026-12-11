<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cint Exchange: stato CORRENTE delle opportunita' ricevute dal Feed (webhook Opportunities).
 *
 * - Una riga per survey_id, aggiornata a ogni variazione: nessuno storico, nessun payload archiviato.
 * - data: oggetto sondaggio completo dell'ultima versione (quote e qualificazioni incluse).
 *   Le colonne scalari servono solo a filtrare/ordinare la lista nel CMS.
 * - feed_timestamp: timestamp "t:" di X-Lucid-Signature del messaggio che ha prodotto la riga.
 *   Unico riferimento temporale previsto dal Feed: un messaggio piu' vecchio non sovrascrive
 *   mai uno piu' recente (retry e consegne fuori ordine).
 */
class CreateCintExchangeSurveysTable extends Migration
{
    public function up()
    {
        Schema::create('cint_exchange_surveys', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->unsignedBigInteger('survey_id')->primary();
            $table->string('survey_name', 255)->nullable();
            $table->string('account_name', 255)->nullable();
            $table->string('country_language', 16)->nullable();
            $table->string('study_type', 32)->nullable();
            $table->boolean('is_live')->default(false);
            $table->string('message_reason', 32)->nullable();
            $table->decimal('revenue_per_interview', 10, 2)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->decimal('bid_length_of_interview', 8, 2)->nullable();
            $table->decimal('bid_incidence', 8, 2)->nullable();
            $table->integer('total_remaining')->nullable();
            $table->mediumText('data')->charset('utf8mb4')->collation('utf8mb4_bin');
            $table->unsignedInteger('feed_timestamp');
            $table->timestamps();

            $table->index('is_live', 'cx_surveys_live');
            $table->index('feed_timestamp', 'cx_surveys_feed_ts');
        });
    }

    public function down()
    {
        Schema::dropIfExists('cint_exchange_surveys');
    }
}

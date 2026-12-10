<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cint Exchange: messaggi webhook Feed ricevuti e VERIFICATI (firma X-Lucid-Signature).
 *
 * - payload: body originale byte per byte (JSON valido => UTF-8), LONGTEXT per payload
 *   fino a 32 MB (limite massimo della sottoscrizione; default Cint 8 MB).
 * - Deduplica: unique (feed_type, signature_timestamp, payload_hash). Un retry con la
 *   stessa firma e' un duplicato; un payload diverso, o lo stesso payload firmato in un
 *   altro momento, e' un messaggio nuovo (nessun aggiornamento legittimo perso).
 * - InnoDB esplicito. Requisiti server per payload grandi: max_allowed_packet maggiore del
 *   payload massimo (es. 64M) e redo log InnoDB almeno 10 volte il payload massimo.
 */
class CreateCintExchangeWebhookMessagesTable extends Migration
{
    public function up()
    {
        Schema::create('cint_exchange_webhook_messages', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->bigIncrements('id');
            $table->string('feed_type', 32);                          // opportunities (in futuro respondent_outcomes)
            $table->char('payload_hash', 64)->charset('ascii')->collation('ascii_bin'); // sha256 del body grezzo
            $table->unsignedInteger('signature_timestamp');           // t: dell'header (unix UTC)
            $table->string('signature_version', 8);                   // v1
            $table->string('signature_key_id', 64);                   // ID completo della chiave che ha verificato
            $table->unsignedTinyInteger('signature_count')->default(1); // >1 durante una rotazione chiavi
            $table->longText('payload')->charset('utf8mb4')->collation('utf8mb4_bin');
            $table->unsignedInteger('payload_bytes');
            $table->unsignedInteger('item_count')->nullable();        // elementi nel payload, se riconoscibili
            $table->string('status', 20)->default('received');        // received | processing | processed | failed | ignored
            $table->text('processing_error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->unsignedInteger('delivery_count')->default(1);    // consegne ricevute (retry inclusi)
            $table->string('remote_ip', 45)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('last_received_at')->nullable();
            $table->timestamps();

            $table->unique(['feed_type', 'signature_timestamp', 'payload_hash'], 'cx_webhook_dedup');
            $table->index(['status', 'id'], 'cx_webhook_status');
            $table->index('received_at', 'cx_webhook_received');
        });
    }

    public function down()
    {
        Schema::dropIfExists('cint_exchange_webhook_messages');
    }
}

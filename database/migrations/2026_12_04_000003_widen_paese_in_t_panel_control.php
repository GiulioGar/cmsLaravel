<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class WidenPaeseInTPanelControl extends Migration
{
    public function up()
    {
        // Spazio per la configurazione multicountry (vedi MulticountryService).
        DB::statement('ALTER TABLE t_panel_control MODIFY paese VARCHAR(255) NULL');
    }

    public function down()
    {
        // In modalita' stretta fallisce se esistono configurazioni piu' lunghe di 45 caratteri.
        DB::statement('ALTER TABLE t_panel_control MODIFY paese VARCHAR(45) NULL');
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddTestPanelToTFornitoripanel extends Migration
{
    private const PANEL_CODE = 99;
    private const PANEL_NAME = 'Test';

    public function up()
    {
        // Se una voce Test e' gia' stata creata dalla modale Gestione Panel non fa nulla.
        if (DB::table('t_fornitoripanel')->where('name', self::PANEL_NAME)->exists()) {
            return;
        }

        if (DB::table('t_fornitoripanel')->where('panel_code', self::PANEL_CODE)->exists()) {
            throw new RuntimeException('panel_code ' . self::PANEL_CODE . ' gia\' usato in t_fornitoripanel.');
        }

        DB::table('t_fornitoripanel')->insert([
            'panel_code' => self::PANEL_CODE,
            'name' => self::PANEL_NAME,
            'complete' => 0,
            'spesa' => 0,
        ]);
    }

    public function down()
    {
        DB::table('t_fornitoripanel')
            ->where('panel_code', self::PANEL_CODE)
            ->where('name', self::PANEL_NAME)
            ->delete();
    }
}

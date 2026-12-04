<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class FixProvinceRegionCodesInTUserInfo extends Migration
{
    public function up()
    {
        // Campobasso (province_id 20) era codificata in Sardegna: il Molise risultava vuoto.
        DB::table('t_user_info')
            ->where('province_id', 20)
            ->where('reg', 14)
            ->update(['reg' => 11]);

        // Verbano-Cusio-Ossola (province_id 98) senza regione/area: Piemonte, Nord Ovest.
        DB::table('t_user_info')
            ->where('province_id', 98)
            ->where('reg', 99)
            ->update(['reg' => 12]);

        DB::table('t_user_info')
            ->where('province_id', 98)
            ->where('area', 99)
            ->update(['area' => 1]);
    }

    public function down()
    {
        DB::table('t_user_info')
            ->where('province_id', 20)
            ->where('reg', 11)
            ->update(['reg' => 14]);

        DB::table('t_user_info')
            ->where('province_id', 98)
            ->where('reg', 12)
            ->update(['reg' => 99]);

        DB::table('t_user_info')
            ->where('province_id', 98)
            ->where('area', 1)
            ->update(['area' => 99]);
    }
}

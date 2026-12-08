<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Оплату подбора руками отмечает только Андрей и владелец (08.12.2026, владелец: «оплату комиссии, если она не включена в счёт,
 * проставлять может ТОЛЬКО Андрей», «у Кати тоже убрать»; `Billing\FeeTakers`): строка «Принимает оплату подбора» в «Ответственных»
 * (`Responsibility::FEE_TAKER`), Андрею — сразу.
 */
return new class extends Migration
{
    public function up(): void
    {
        $andrey = DB::table('users')->where('name', 'Андрей Кузнецов')->whereJsonContains('roles', 'admin')->value('id');
        if ($andrey && ! DB::table('offer_tab_owners')->where('preset', 'fee_taker')->where('user_id', $andrey)->exists()) {
            DB::table('offer_tab_owners')->insert(['preset' => 'fee_taker', 'user_id' => $andrey, 'scope' => 'all', 'notify' => false, 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('offer_tab_owners')->where('preset', 'fee_taker')->delete();
    }
};

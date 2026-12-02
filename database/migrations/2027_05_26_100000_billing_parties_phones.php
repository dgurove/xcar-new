<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Телефоны покупателя списком (02.12.2026, владелец: «сразу несколько телефонов чипами»): `phones` jsonb — все номера,
 * первый — по-прежнему в `phone` (его читают ссылки оплаты, документы, прежние экраны). Записанный телефон — первым в список.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_parties', function (Blueprint $table) {
            $table->jsonb('phones')->nullable()->after('phone');
        });
        DB::statement("update billing_parties set phones = jsonb_build_array(phone) where phone is not null and trim(phone) <> ''");
    }

    public function down(): void
    {
        Schema::table('billing_parties', function (Blueprint $table) {
            $table->dropColumn('phones');
        });
    }
};

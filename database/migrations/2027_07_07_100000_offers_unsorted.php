<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Неразобранное» (14.12.2026, владелец: «в раздел „Из писем“ никто никогда не заходит»; «должна быть задача для всех»): черновик,
 * который почта завела из цепочки, не уверенная, что это предложение (`AutoOffer`), — до решения человека только в своей вкладке.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $t) {
            $t->timestamp('unsorted_at')->nullable();
            // Почему почта не уверена («ответ в переписке», «вендор не узнан») — строкой в плашке окна.
            $t->string('unsorted_why', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offers', fn (Blueprint $t) => $t->dropColumn(['unsorted_at', 'unsorted_why']));
    }
};

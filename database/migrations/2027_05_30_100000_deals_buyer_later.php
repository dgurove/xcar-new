<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Гараж менеджера — покупатель и цена потом (03.12.2026, владелец по Camry 2611304926: «выбора Мы / Владислав там вообще не должно
 * быть, покупатель указывается потом»): `deals.buyer_later` — поставщику платит покупатель, которого менеджер назовёт, цену и
 * вознаграждение назначают, когда нашли (`Deal::namesBuyer`). Прежние «платит менеджер» с долей — без признака, как были.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $table->boolean('buyer_later')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $table->dropColumn('buyer_later');
        });
    }
};

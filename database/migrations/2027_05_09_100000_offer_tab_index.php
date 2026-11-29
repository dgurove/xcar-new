<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Готовая раскладка вкладок (29.11.2026, после пяти падений прода по памяти: числа и раскладка гоняли условия всех вкладок по
 * всей базе на каждое событие; `Offers\TabIndex`). `kind`: `offer` — во всех вкладках предложений, где машина подходит
 * (`first` — та, что выбирает раскладка «Всех»), `carcade` — подгруппа «Предложений из закупок», `deal` — вкладка идущей
 * сделки с её делом (`DealTabs`). Внешнего ключа нет: таблица пересобирается целиком, удалённая машина уходит со следующей.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offer_tab_index', function (Blueprint $t) {
            $t->string('kind', 8);
            $t->unsignedBigInteger('offer_id');
            $t->string('tab', 40);
            $t->boolean('first')->default(false);
            $t->boolean('ours')->default(false);
            $t->boolean('carcade')->default(false);
            $t->boolean('overdue')->default(false);
            $t->jsonb('parts')->nullable();
            $t->primary(['kind', 'offer_id', 'tab']);
            $t->index(['kind', 'tab']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offer_tab_index');
    }
};

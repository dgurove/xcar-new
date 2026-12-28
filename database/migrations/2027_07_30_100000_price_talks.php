<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Новая цена в идущей сделке (28.12.2026, Андрей по Mercedes E220d: менеджер взял в работу и пишет «Чуть ещё скидку просит», а
 * открыть ему новую цену нечем) — `Offers\PriceTalk`, действия `Actions\TalkPrice`. Живая запись на сделку одна.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_talks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deal_id')->index()->constrained()->cascadeOnDelete();
            $t->foreignId('offer_id')->index()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $t->string('state', 12);
            // Сумма сделки, когда открыли: поменялась другим путём — разговор окончен (`PriceTalk::holds`).
            $t->unsignedBigInteger('amount_was');
            // Последняя названная цена — наша или его, говорит состояние; `manager_price` — что называл он.
            $t->unsignedBigInteger('price')->nullable();
            $t->unsignedBigInteger('manager_price')->nullable();
            $t->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('moved_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });
        DB::statement("create unique index price_talks_live on price_talks (deal_id) where state in ('asked', 'offered', 'proposed', 'agreed')");
    }

    public function down(): void
    {
        Schema::dropIfExists('price_talks');
    }
};

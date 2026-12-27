<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Архив из «Без подтверждений» (27.12.2026, владелец: «если по ней пришло письмо, пусть обязательно достаётся из архива»): когда у машины
 * кончился приём — метка, по которой письмо поставщика её вернёт (`ReviveClosed`). Уже убранным оттуда (выставляли, приём кончился, сделки
 * не было) — со времени архива.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', fn (Blueprint $t) => $t->timestamp('unsold_closed_at')->nullable());
        DB::update("update offers o set unsold_closed_at = e.created_at from car_events e
            where o.state = 'archived' and o.published_at is not null and o.bids_close_at < e.created_at and o.floor_price > 0
              and e.id = (select max(x.id) from car_events x where x.offer_id = o.id and x.type = 'state_changed' and x.payload->>'to' = 'archived')
              and e.payload->>'from' = 'draft' and not exists (select 1 from deals d where d.offer_id = o.id)");
    }

    public function down(): void
    {
        Schema::table('offers', fn (Blueprint $t) => $t->dropColumn('unsold_closed_at'));
    }
};

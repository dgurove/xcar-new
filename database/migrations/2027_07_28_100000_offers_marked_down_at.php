<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Метка «Уценка» (28.12.2026, Андрей: фильтр рядом с «Новые» и «Горящие»; `Offers\Markdown`): когда ТС снизили закупочную или цену
 * продажи. Тем, что сейчас в продаже и последней сменой цены подешевели, — сразу, временем той правки; запросом мимо моделей: ни
 * уведомлений, ни сдвига дат.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', fn (Blueprint $t) => $t->timestamp('marked_down_at')->nullable());
        DB::update("update offers o set marked_down_at = m.created_at from (
                select distinct on (x.offer_id) x.offer_id, x.created_at, x.was, x.now from (
                    select e.offer_id, e.id, e.created_at, (e.payload->'changes'->k.f->>1)::numeric as now,
                        coalesce(nullif((e.payload->'changes'->k.f->>0)::numeric, 0), (select (p.payload->'changes'->k.f->>0)::numeric from car_events p
                            where p.offer_id = e.offer_id and p.type = 'updated' and p.id < e.id and (p.payload->'changes'->k.f->>0)::numeric > 0 order by p.id desc limit 1)) as was
                    from car_events e cross join (values ('floor_price'), ('asking_price')) k(f)
                    where e.type = 'updated' and e.payload->'changes' ?? k.f and e.offer_id in (select id from offers where state = 'open')
                ) x where x.now > 0 and x.was > 0 and x.now <> x.was order by x.offer_id, x.id desc, (x.now < x.was) desc
            ) m where m.offer_id = o.id and m.now < m.was and o.state = 'open'");
    }

    public function down(): void
    {
        Schema::table('offers', fn (Blueprint $t) => $t->dropColumn('marked_down_at'));
    }
};

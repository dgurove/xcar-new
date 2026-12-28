<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Уценка» — только от цены продажи (28.12.2026, Андрей: «то что страховая уценивает, уценка не должна гореть»; `Offers\Markdown`): снять
 * метку там, где дешевле стала одна закупочная. Ручная метка «Уценка» из справочника (20.10.2026) стояла рядом с ней второй: у ТС в
 * продаже и в черновике с ценой вместо неё — новая, сама уходит. Запросом мимо моделей: ни уведомлений, ни сдвига дат.
 */
return new class extends Migration
{
    public function up(): void
    {
        $near = "e.offer_id = offers.id and e.type = 'updated' and e.created_at between offers.marked_down_at - interval '3 seconds' and offers.marked_down_at + interval '3 seconds'";
        DB::update("update offers set marked_down_at = null where marked_down_at is not null
            and exists (select 1 from car_events e where {$near} and jsonb_exists(e.payload->'changes', 'floor_price'))
            and not exists (select 1 from car_events e where {$near} and jsonb_exists(e.payload->'changes', 'asking_price'))");
        DB::update("update offers set marked_down_at = coalesce(marked_down_at, now() at time zone 'Europe/Moscow')
            where jsonb_exists(tags, 'Уценка') and asking_price > 0 and state in ('open', 'draft')");
        DB::update("update offers set tags = tags - 'Уценка', tag_colors = tag_colors - 'Уценка' where jsonb_exists(tags, 'Уценка')");
        DB::delete("delete from tag_vendor where tag_id in (select id from tags where name = 'Уценка')");
        DB::delete("delete from tags where name = 'Уценка'");
    }

    public function down(): void {}
};

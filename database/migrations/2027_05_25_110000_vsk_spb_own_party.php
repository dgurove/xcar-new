<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Свой плательщик у «ВСК СПб» (02.12.2026): реестр хранения — один на контрагента и продавца (`Closing::groupOf`), и на общем с
 * ВСК контрагенте машины Москвы и Питера снова сходились в один реестр (с именем «ВСК СПб»). Как у Альфы СПб — отдельная запись
 * юрлица: реквизиты копией ВСК, КПП и адрес питерского филиала, если другие, вписывают в «Реквизитах». Счетов и переписки по
 * реестрам ВСК ещё не было — ничего отправленного не перевязывается.
 */
return new class extends Migration
{
    public function up(): void
    {
        $spb = DB::table('vendors')->where('name', 'ВСК СПб')->first();
        $vsk = DB::table('vendors')->where('name', 'ВСК')->whereNull('crm_vendor_id')->first();
        if (! $spb || ! $vsk || ! $vsk->party_id || $spb->party_id !== $vsk->party_id) {
            return;
        }
        $party = (array) DB::table('billing_parties')->where('id', $vsk->party_id)->first();
        unset($party['id']);
        $id = DB::table('billing_parties')->insertGetId(array_merge($party, ['seller' => null, 'created_at' => now(), 'updated_at' => now()]));
        DB::table('vendors')->where('id', $spb->id)->update(['party_id' => $id, 'updated_at' => now()]);
        // Сверка отправленных и сводка «Счетов и актов» считаются заново (ключ кэша — последние `updated_at`).
        DB::table('park_vehicles')->where('vendor_id', $spb->id)->update(['updated_at' => now()]);
    }

    public function down(): void {}
};

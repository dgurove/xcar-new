<?php

use App\Park\Vehicle;
use App\Vendors\Vendor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «ВСК СПб» — свой вендор парковки, как «АльфаСтрахование СПб» (02.12.2026, владелец: «в park.xcar надо тоже разделить
 * Альфу и Альфу СПб, так же ВСК и ВСК СПб» — после разбора, почему Питер мало приносит: реестры и счета идут по вендору).
 * В CRM это та же «ВСК» (`crm_vendor_id`). Условия, юрлицо и прайс — копией ВСК (их потом правят в «Вендорах» парковки),
 * парковка по умолчанию — Краснопутиловская, заявки — с питерских адресов ВСК (`*.spb@vsk.ru`: точный адрес главнее домена
 * `vsk.ru` у ВСК). К нему переходят ТС ВСК на питерской парковке, контакты и ветки писем питерских адресов.
 */
return new class extends Migration
{
    private const SPB_SENDERS = ['neshicheva.spb@vsk.ru', 'barkovskaya.spb@vsk.ru'];

    public function up(): void
    {
        $vsk = DB::table('vendors')->where('name', 'ВСК')->whereNull('crm_vendor_id')->first();
        $yard = DB::table('park_yards')->where('name', 'Краснопутиловская')->value('id');
        if (! $vsk || ! $yard || DB::table('vendors')->where('name', 'ВСК СПб')->exists()) {
            return;
        }

        $row = (array) $vsk;
        unset($row['id']);
        $id = DB::table('vendors')->insertGetId(array_merge($row, [
            'name' => 'ВСК СПб',
            'crm_vendor_id' => $vsk->id,
            'home_yard_id' => $yard,
            'senders' => json_encode([]),
            'park_senders' => json_encode(self::SPB_SENDERS),
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        // Прайс — действующие строки ВСК.
        DB::table('park_tariffs')->where('vendor_id', $vsk->id)->whereNull('valid_to')->get()->each(function ($t) use ($id) {
            $t = (array) $t;
            unset($t['id']);
            DB::table('park_tariffs')->insert(array_merge($t, ['vendor_id' => $id, 'created_at' => now(), 'updated_at' => now()]));
        });

        DB::table('vendor_contacts')->where('vendor_id', $vsk->id)->whereIn('email', self::SPB_SENDERS)->update(['vendor_id' => $id, 'updated_at' => now()]);

        // Ветки писем парковки, где писали только питерские адреса (и мы).
        $threads = DB::table('mail_threads')->where('vendor_id', $vsk->id)
            ->whereExists(fn ($q) => $q->from('mail_messages')->whereColumn('mail_messages.thread_id', 'mail_threads.id')->whereIn(DB::raw('lower(from_email)'), self::SPB_SENDERS))
            ->whereNotExists(fn ($q) => $q->from('mail_messages')->whereColumn('mail_messages.thread_id', 'mail_threads.id')->where('direction', 'in')
                ->whereNotIn(DB::raw('lower(from_email)'), self::SPB_SENDERS))
            ->pluck('id');
        DB::table('mail_threads')->whereIn('id', $threads)->update(['vendor_id' => $id]);

        // ТС — моделью: сутки хранения, город и строки списков пересчитываются сами.
        Vehicle::withoutGlobalScopes()->where('vendor_id', $vsk->id)
            ->where(fn ($q) => $q->where('yard_id', $yard)->orWhere(fn ($n) => $n->whereNull('yard_id')->where('city_id', DB::table('park_yards')->where('id', $yard)->value('settlement_id'))))
            ->get()->each(fn (Vehicle $v) => $v->update(['vendor_id' => $id]));

        // Логотип — тот же.
        $source = Vendor::find($vsk->id)?->getFirstMedia('logo');
        $source && rescue(fn () => $source->copy(Vendor::find($id), 'logo', 'media'));
    }

    public function down(): void {}
};

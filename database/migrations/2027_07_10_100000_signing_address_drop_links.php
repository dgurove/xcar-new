<?php

use App\Offers\SigningLetter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Адрес подписания без ссылок на карты (16.12.2026, владелец по Альфе: «ссылка на карты вообще нигде не нужна, только адрес»):
 * записанное до правки `SigningLetter::bare` — адрес сделки, офис вендора и строки шага в «Истории» (`stage_entered` `what`). Только
 * ссылка внутри строки, сам адрес остаётся.
 */
return new class extends Migration
{
    private const LINK = '(<(mailto|tel|https?):|https?://)';

    public function up(): void
    {
        foreach (DB::table('deals')->where('signing_address', '~*', self::LINK)->get(['id', 'signing_address']) as $d) {
            DB::table('deals')->where('id', $d->id)->update(['signing_address' => SigningLetter::bare((string) $d->signing_address) ?: null]);
        }
        foreach (DB::table('vendors')->whereNotNull('signing_office')->get(['id', 'signing_office']) as $v) {
            $office = json_decode((string) $v->signing_office, true);
            if (is_array($office) && preg_match('~'.self::LINK.'~i', (string) ($office['address'] ?? ''))) {
                $office['address'] = SigningLetter::bare((string) $office['address']) ?: null;
                DB::table('vendors')->where('id', $v->id)->update(['signing_office' => json_encode($office, JSON_UNESCAPED_UNICODE)]);
            }
        }
        foreach (DB::table('car_events')->where('type', 'stage_entered')->whereRaw('payload::text ~* ?', [self::LINK])->get(['id', 'payload']) as $e) {
            $payload = json_decode((string) $e->payload, true);
            if (! is_array($payload) || ! isset($payload['what'])) {
                continue;
            }
            $payload['what'] = is_array($payload['what'])
                ? array_map(fn ($w) => is_string($w) ? SigningLetter::bare($w) : $w, $payload['what'])
                : SigningLetter::bare((string) $payload['what']);
            DB::table('car_events')->where('id', $e->id)->update(['payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void {}
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Подпись — отдельно от шаблонов (30.11.2026, владелец: «часть шаблонов имеет подпись, часть нет — из всех убрать»): её
 * дописывает отправка (`Mail\Signoff`). Здесь срезается хвост «С уважением, Андрей Кузнецов» / «ООО «ПРАЙМ»» / «С уважением.»
 * у шаблонов писем и у ждущих запланированных писем (их тело уже собрано).
 */
return new class extends Migration
{
    private const TEXT = '/\s*\R\s*С уважением[,.]?\s*(?:\R\s*(?:Андрей Кузнецов|ООО «ПРАЙМ»)\s*)?$/u';

    private const HTML = '/(?:<div>\s*<br>\s*<\/div>\s*)*<div>\s*С уважением[,.]?\s*(?:<br>\s*(?:Андрей Кузнецов|ООО «ПРАЙМ»)\s*)?<\/div>(?:\s*<div>\s*<br>\s*<\/div>)*\s*$/u';

    public function up(): void
    {
        foreach (DB::table('mail_templates')->where('kind', 'letter')->where('body', 'like', '%С уважением%')->get(['id', 'body']) as $t) {
            $body = preg_replace(self::TEXT, '', (string) $t->body);
            if ($body !== null && $body !== $t->body) {
                DB::table('mail_templates')->where('id', $t->id)->update(['body' => $body, 'updated_at' => now()]);
            }
        }
        foreach (DB::table('planned_letters')->where('state', 'pending')->get(['id', 'data']) as $p) {
            $data = json_decode((string) $p->data, true) ?: [];
            $body = preg_replace(self::HTML, '', (string) ($data['body'] ?? ''));
            if ($body !== null && $body !== ($data['body'] ?? '')) {
                DB::table('planned_letters')->where('id', $p->id)->update(['data' => json_encode(['body' => $body] + $data, JSON_UNESCAPED_UNICODE)]);
            }
        }
    }

    public function down(): void {}
};

<?php

use App\Users\User;
use Illuminate\Database\Migrations\Migration;

/**
 * Почта парковки — снять (12.12.2026, владелец по снимку почты Андрея: «зачем это слать на почту админа?»): «Парковка» и
 * «Парковка: оплаты» включила миграция `mail_opt_in` 06.11 всем с ролью парковки — это админы; сами они её не выбирали.
 */
return new class extends Migration
{
    public function up(): void
    {
        // `?|` PDO принимает за параметр — `jsonb_exists_any` вместо него (иначе миграция падает синтаксической ошибкой).
        User::query()->whereRaw("jsonb_exists_any((notification_settings->'mail_on')::jsonb, array['park','park_money'])")->get()->each(function (User $u) {
            $s = $u->notification_settings;
            $s['mail_on'] = array_values(array_diff($s['mail_on'] ?? [], ['park', 'park_money']));
            $u->forceFill(['notification_settings' => $s])->saveQuietly();
        });
    }

    public function down(): void {}
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * JIT базы выключен целиком (18.12.2026). У нас короткие запросы по тысячам строк, а составные (поиск словами, круг модератора,
 * подзапросы колеса) база оценивает дороже `jit_above_cost` и сначала компилирует их: на проде «Audi Q5 2026» в «Оплатах» —
 * 4,9 с, локально тот же запрос 245 мс с JIT и 22 без; «газель» в поиске — 408 мс компиляции из 515. До этого его снимали
 * по месту (`set local jit = off` в поиске и списке предложений) — каждое новое место ловило то же заново.
 * Действует на новые соединения (после выкладки воркеры перезапускаются). Где роль приложения не владелец базы — пропуск.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->jit('off');
    }

    public function down(): void
    {
        $this->jit(null);
    }

    private function jit(?string $value): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! DB::scalar('select pg_get_userbyid(datdba) = current_user from pg_database where datname = current_database()')) {
            return;
        }
        $db = '"'.str_replace('"', '""', DB::getDatabaseName()).'"';
        DB::statement($value === null ? "alter database {$db} reset jit" : "alter database {$db} set jit = {$value}");
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Поставщик подтвердил оплату» — только когда покупатель платит поставщику (07.12.2026, владелец по 7806/046/03674/26: «тут
 * платят на ООО Р.О.С., каким боком тут кнопка „Поставщик подтвердил оплату“?»). Выход сотрудника на шаге, где у менеджера
 * есть ветка Р.О.С. (Альфа, Энергогарант), получает ветку `not_ros` (`Outcome::fits`); у ИНСАЙТа ветки Р.О.С. нет — не трогаем.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("update workflow_exits e set branch = 'not_ros', updated_at = now()
            where e.actor = 'staff' and e.label = 'Поставщик подтвердил оплату' and coalesce(e.branch, '') = ''
              and exists (select 1 from workflow_exits m where m.stage_id = e.stage_id and m.actor = 'manager' and m.branch = 'ros')");
    }

    public function down(): void
    {
        DB::statement("update workflow_exits set branch = null where actor = 'staff' and label = 'Поставщик подтвердил оплату' and branch = 'not_ros'");
    }
};

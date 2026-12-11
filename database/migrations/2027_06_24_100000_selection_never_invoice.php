<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Подбор отдельно от ТС — только ссылкой ПРАЙМ или наличными (11.12.2026, владелец: «никогда по счёту — для счёта нужны договор и
 * акт»; «Р.О.С. — только частью счёта за ТС через Р.О.С.»): запрошенные счета за подбор снова ссылки, выбор продавца подбора снят.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('billing_invoices')->where('kind', 'selection')->where('state', 'issued')->whereNotNull('requested_at')
            ->update(['requested_at' => null, 'requested_by' => null, 'updated_at' => now()]);
        DB::table('deals')->whereNotNull('fee_seller')->update(['fee_seller' => null]);
    }

    public function down(): void {}
};

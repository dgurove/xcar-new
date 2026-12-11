<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ссылка на оплату — «по СБП или банковской картой» (11.12.2026, владелец: «везде писать „Ссылка на оплату по СБП или банковской
 * картой“», без «картой, СБП или SberPay»). Этапы, блоки и открытые дела — только строки, равные прежнему пресету: правленное руками
 * не трогаем.
 */
return new class extends Migration
{
    private const OLD = 'Оплатить можно по ссылке под счётом картой, СБП или SberPay, оплата отметится сама. Или по реквизитам из счёта, тогда нужно приложить документ об оплате';

    private const NEW = 'Оплатить можно по ссылке под счётом по СБП или банковской картой, оплата отметится сама. Или по реквизитам из счёта, тогда нужно приложить документ об оплате';

    public function up(): void
    {
        $this->swap(self::OLD, self::NEW);
    }

    public function down(): void
    {
        $this->swap(self::NEW, self::OLD);
    }

    private function swap(string $from, string $to): void
    {
        DB::table('workflow_stages')->where('ask_text', $from)->update(['ask_text' => $to]);
        DB::table('workflow_blocks')->where('text', $from)->update(['text' => $to]);
        DB::table('requirements')->where('text', $from)->update(['text' => $to]);
    }
};

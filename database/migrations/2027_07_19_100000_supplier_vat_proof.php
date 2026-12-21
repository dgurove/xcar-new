<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * НДС поставщика, поставленный письмом или документом, — с основанием и прежней ставкой (21.12.2026, владелец по 1010580/2026: скан
 * договора комиссии снял 22 % Андрея, «доведи до ума, чтобы без косяков»):
 * — `supplier_vat_proof` — откуда: цитата, файл (имя и ссылка), письмо; `was` — ставка человека, которую автомат перебил (для
 *   «Вернуть» и уведомления «было → стало»);
 * — `supplier_vat_ask` — «без НДС» поставщика против выбора человека, а другое о машине говорит «с НДС»: ставка не меняется, в сделке
 *   вопрос с цитатой «Без НДС» / «Оставить» (`SupplierVat::ask`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $t) {
            $t->json('supplier_vat_proof')->nullable();
            $t->json('supplier_vat_ask')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $t) {
            $t->dropColumn(['supplier_vat_proof', 'supplier_vat_ask']);
        });
    }
};

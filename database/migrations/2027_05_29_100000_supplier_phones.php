<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Номера сотрудников поставщиков (03.12.2026, сделка 578: телефон из подписи Марины Кардышевой, Т-Страхование, встал контактом
 * владельца, менеджер позвонил ей; владелец: «контакт из подписи ни в коем случае никогда не должен попадать к менеджеру»).
 * `supplier_phones` — реестр (`Offers\SupplierPhones`): номер нормализованный, откуда узнали (подпись, рядом с почтой поставщика,
 * повтор по разным машинам, руками), что он убрал из машин (`purged` — «Снять отметку» вернёт). `letter_phones` — номера своих слов писем поставщика по машинам: по ним виден повтор.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_phones', function (Blueprint $t) {
            $t->id();
            $t->string('phone', 20)->unique();
            $t->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
            $t->string('source', 20);
            $t->unsignedBigInteger('message_id')->nullable();
            $t->string('sender', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Что номер убрал из машин (`SupplierPhones::purge`): «Снять отметку» возвращает это на место.
            $t->jsonb('purged')->nullable();
            $t->timestamps();
        });
        Schema::create('letter_phones', function (Blueprint $t) {
            $t->unsignedBigInteger('message_id');
            $t->string('phone', 20);
            $t->unsignedBigInteger('car_id')->nullable();
            $t->primary(['message_id', 'phone']);
            $t->index(['phone', 'car_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('letter_phones');
        Schema::dropIfExists('supplier_phones');
    }
};

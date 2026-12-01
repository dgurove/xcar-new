<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Поставщик написал по вывозу (01.12.2026, владелец по 696962: «Совком пишет „ждёт звонка“ — почему это сразу не в логистике»):
 * письмо поставщика о вывозе («готовы к передаче», «ждёт звонка», «по вопросам вывоза свяжитесь») отмечает вывоз — дело
 * «Поставщик написал» в логистике и в «Вывозе» CRM, пока его не разобрали (`Logistics\PickupMail`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transports', function (Blueprint $t) {
            $t->timestamp('supplier_wrote_at')->nullable();
            $t->foreignId('supplier_wrote_message_id')->nullable()->constrained('mail_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transports', function (Blueprint $t) {
            $t->dropConstrainedForeignId('supplier_wrote_message_id');
            $t->dropColumn('supplier_wrote_at');
        });
    }
};

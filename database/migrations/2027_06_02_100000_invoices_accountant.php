<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Документ месяца парковки — сначала бухгалтеру на УПД (04.12.2026, владелец: «то, что скорректировали, отправлять не
 * страховой, а нашему бухгалтеру Александру Пауну; он пришлёт счёт-фактуру, счёт и акт — их и отправить»): когда и каким
 * письмом ушёл бухгалтеру; `sent_at` — по-прежнему ушёл страховой.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_invoices', function (Blueprint $t) {
            $t->timestamp('accountant_sent_at')->nullable();
            $t->foreignId('accountant_message_id')->nullable()->constrained('mail_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('billing_invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('accountant_message_id');
            $t->dropColumn('accountant_sent_at');
        });
    }
};

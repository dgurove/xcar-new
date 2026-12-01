<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * СБП по QR-наклейке и надбавка за карту (01.12.2026): у попытки — сколько заплачено сверх суммы счёта (надбавка ЮKassa
 * 3,4 % или копейки, что развели две ждущие оплаты по наклейке). Чек кассы — по оплате счёта: оплату по наклейке привязывают
 * и руками в CRM, попытки у неё может не быть.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_acquiring_payments', function (Blueprint $t) {
            $t->decimal('surcharge', 12, 2)->default(0)->after('amount');
        });
        Schema::table('billing_receipts', function (Blueprint $t) {
            $t->foreignId('attempt_id')->nullable()->change();
            $t->foreignId('payment_id')->nullable()->after('attempt_id')->constrained('billing_payments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('billing_receipts', fn (Blueprint $t) => $t->dropConstrainedForeignId('payment_id'));
        Schema::table('billing_acquiring_payments', fn (Blueprint $t) => $t->dropColumn('surcharge'));
    }
};

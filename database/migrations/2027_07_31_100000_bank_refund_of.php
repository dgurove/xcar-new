<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Списание «Возврат денежных средств за …» помнит поступление, которое вернули (29.12.2026, `Bank\Actions\ApplyRefund`). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_bank_transactions', function (Blueprint $t) {
            $t->foreignId('refund_of_id')->nullable()->index()->constrained('billing_bank_transactions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('billing_bank_transactions', fn (Blueprint $t) => $t->dropConstrainedForeignId('refund_of_id'));
    }
};

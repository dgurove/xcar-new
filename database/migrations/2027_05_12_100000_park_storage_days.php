<?php

use App\Billing\StorageDays;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Сутки хранения готовой таблицей (30.11.2026, `Billing\StorageDays`): строка на ТС и сутки, чем выставлены — строкой счёта
 * (`charge_id`) или вне системы (`outside`). Заполняется здесь же: сутки всех ТС, прежние счета, «выставлено по».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('park_storage_days', function (Blueprint $t) {
            $t->foreignId('vehicle_id')->constrained('park_vehicles')->cascadeOnDelete();
            $t->date('day');
            $t->string('payer', 16);
            $t->decimal('rate', 14, 4);
            $t->decimal('amount', 14, 4);
            $t->foreignId('yard_id')->nullable();
            $t->foreignId('charge_id')->nullable()->constrained('billing_charges')->nullOnDelete();
            $t->boolean('outside')->default(false);
            $t->primary(['vehicle_id', 'day']);
            $t->index('charge_id');
        });
        DB::statement('create index park_storage_days_open on park_storage_days (day) where charge_id is null and not outside and amount > 0');

        StorageDays::backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('park_storage_days');
    }
};

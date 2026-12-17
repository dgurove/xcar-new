<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ТС, убранная из документа месяца (17.12.2026, по СОГАЗу Москва: «убрать временно из списка за ноябрь мерс CLA, за ноябрь без
 * него доки отправить»): её сутки этого месяца остаются невыставленными, документ собирается без неё (`Billing\ClosingHolds`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('park_closing_holds', function (Blueprint $t) {
            $t->foreignId('vehicle_id')->constrained('park_vehicles')->cascadeOnDelete();
            $t->date('month');
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->primary(['vehicle_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('park_closing_holds');
    }
};

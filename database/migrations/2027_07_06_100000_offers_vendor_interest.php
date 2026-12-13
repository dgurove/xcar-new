<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Интерес поставщику без сделки (13.12.2026, владелец: «проявили интерес Альфе, но в сделку никому не отдали»; `Offers\VendorInterest`):
 * когда ушло письмо о покупке без сделки и когда поставщик ответил на него («ГОТС поступили на реализацию…»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $t) {
            $t->timestamp('vendor_interest_at')->nullable();
            $t->timestamp('vendor_ready_at')->nullable();
            $t->unsignedBigInteger('vendor_ready_message_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offers', fn (Blueprint $t) => $t->dropColumn(['vendor_interest_at', 'vendor_ready_at', 'vendor_ready_message_id']));
    }
};

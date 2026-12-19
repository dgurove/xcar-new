<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Напомнили ли за сутки до конца «только вам» (`RemindExclusiveEnding`, 19.12.2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offer_estimates', function (Blueprint $t) {
            $t->timestamp('exclusive_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offer_estimates', function (Blueprint $t) {
            $t->dropColumn('exclusive_reminded_at');
        });
    }
};

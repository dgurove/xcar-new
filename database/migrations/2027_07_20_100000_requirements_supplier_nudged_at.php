<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Когда напомнили менеджеру про срок счёта поставщика (22.12.2026, `Offers\Actions\RemindSupplierPay`): второй раз за день не шлём. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requirements', fn (Blueprint $t) => $t->timestamp('supplier_nudged_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('requirements', fn (Blueprint $t) => $t->dropColumn('supplier_nudged_at'));
    }
};

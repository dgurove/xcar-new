<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Почта, введённая плательщиком на странице оплаты, — отдельно от почты ссылки (02.12.2026, владелец: ввёл тестовую — «не
 * уходит, даже если стираю, пусть не запоминается, если не оплатили»): `checkout_email` — для текущей оплаты (шлюз, чек),
 * в `payer_email` она переходит только при оплате; `payer_email` — почта, известная от нас (сотрудник, менеджер).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_pay_links', function (Blueprint $table) {
            $table->string('checkout_email')->nullable()->after('payer_email');
        });
    }

    public function down(): void
    {
        Schema::table('billing_pay_links', function (Blueprint $table) {
            $table->dropColumn('checkout_email');
        });
    }
};

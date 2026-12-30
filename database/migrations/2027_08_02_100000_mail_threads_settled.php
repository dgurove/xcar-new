<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Не про ТС» у переписки (30.12.2026, `Mail\Unhandled`): кто и когда решил и какие номера в ней тогда были. Письма до запуска
 * просмотрены руками 30.12.2026 — отмечены без человека: такую ветку зажигает любое новое письмо, а решённую человеком — только новый номер.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_threads', function (Blueprint $table) {
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('settled_keys')->nullable();
        });
        DB::table('mail_threads')->whereNull('offer_id')->whereNull('vehicle_id')
            ->where(fn ($w) => $w->whereNull('last_message_at')->orWhere('last_message_at', '<', '2026-12-29'))
            ->update(['settled_at' => now(), 'settled_keys' => DB::raw('keys')]);
    }

    public function down(): void
    {
        Schema::table('mail_threads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('settled_by');
            $table->dropColumn(['settled_at', 'settled_keys']);
        });
    }
};

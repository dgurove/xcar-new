<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Журнал напоминаний поставщику (01.12.2026, владелец: «в настройках раздел „Напоминания поставщикам“ — частота и статистика»):
 * что, кому, когда и ответил ли поставщик после него (`Offers\SupplierNudge`). Прошлые — из «Истории» (`car_events`, `payload->nudge`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_nudges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('deal_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 20);
            $t->foreignId('message_id')->nullable()->constrained('mail_messages')->nullOnDelete();
            $t->foreignId('by_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('sent_at');
            $t->timestamp('answered_at')->nullable();
            $t->index(['kind', 'sent_at']);
            $t->index(['offer_id', 'sent_at']);
        });

        DB::statement(<<<'SQL'
            insert into supplier_nudges (offer_id, deal_id, vendor_id, kind, message_id, by_id, sent_at)
            select e.offer_id, o.deal_id, o.vendor_id, e.payload->>'nudge',
                   case when (e.payload->>'letter') ~ '^\d+$' and exists (select 1 from mail_messages m where m.id = (e.payload->>'letter')::bigint)
                        then (e.payload->>'letter')::bigint end,
                   e.user_id, e.created_at
            from car_events e join offers o on o.id = e.offer_id
            where e.payload->>'nudge' is not null
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_nudges');
    }
};

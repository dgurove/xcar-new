<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Беру в работу» за менеджера от модератора — с согласованием админа (07.12.2026, владелец: «Алина хочет нажимать „Беру в работу“
 * за менеджера, но пусть у Андрея спрашивает»; `Offers\TakeApprovals`). Запрос — `take_approvals`, одна открытая на сделку. Кому пишем
 * — строка «Согласует «Беру в работу» за менеджера» в «Ответственных» (`Responsibility::TAKE_APPROVER`), Андрею — сразу.
 * Исключение — признак менеджера `users.staff_takes` (тот же день: «для Сахиба модераторы могут нажимать, просто дисклеймер»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('take_approvals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $t->foreignId('offer_id')->constrained()->cascadeOnDelete();
            // exit — исход менеджера с шага; consent — «Уже согласился» (наш исход и сразу «Беру в работу»); extra — «Берёт» доп. просьбы.
            $t->string('kind', 16);
            $t->unsignedBigInteger('exit_id')->nullable();
            $t->unsignedBigInteger('stage_id')->nullable();
            $t->unsignedBigInteger('extra_ask_id')->nullable();
            $t->jsonb('fields')->nullable();
            $t->text('note')->nullable();
            $t->foreignId('asked_by')->constrained('users');
            $t->timestamp('pinged_at')->nullable();
            $t->unsignedSmallInteger('pings')->default(0);
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            // approved | declined | withdrawn | void
            $t->string('decision', 16)->nullable();
            $t->timestamps();
            $t->index(['decided_at', 'pinged_at']);
        });
        DB::statement('create unique index take_approvals_open on take_approvals (deal_id) where decided_at is null');

        Schema::table('users', fn (Blueprint $t) => $t->boolean('staff_takes')->default(false));
        DB::table('users')->where('name', 'Сахиб Галимов')->whereJsonContains('roles', 'manager')->update(['staff_takes' => true]);

        $andrey = DB::table('users')->where('name', 'Андрей Кузнецов')->whereJsonContains('roles', 'admin')->value('id');
        if ($andrey && ! DB::table('offer_tab_owners')->where('preset', 'take_approver')->where('user_id', $andrey)->exists()) {
            DB::table('offer_tab_owners')->insert(['preset' => 'take_approver', 'user_id' => $andrey, 'scope' => 'all', 'notify' => true, 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('offer_tab_owners')->where('preset', 'take_approver')->delete();
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('staff_takes'));
        Schema::dropIfExists('take_approvals');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Отложить» задачу с причиной (22.12.2026, `Tasks\Actions\SnoozeTask`). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->timestamp('snoozed_until')->nullable();
            $t->string('snooze_why', 240)->nullable();
            $t->unsignedBigInteger('snoozed_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', fn (Blueprint $t) => $t->dropColumn(['snoozed_until', 'snooze_why', 'snoozed_by']));
    }
};

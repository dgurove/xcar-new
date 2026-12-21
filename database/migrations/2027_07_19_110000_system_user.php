<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Свой пользователь для того, что сделал не человек (21.12.2026, владелец: «когда автоматически что-то меняется, в истории пишется
 * моё имя, якобы я это вручную сделал, и все думают, что это я накосячил»): до того `Billing\Robot::user()` был первым админом —
 * владельцем. «XCAR» без входа и без ролей в базе: в списки людей, получателей и ответственных не попадает (`withRole`), права —
 * как у админа в коде (`User::roleSet`). В «Истории» — «Автоматически».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('system')->default(false);
        });
        DB::table('users')->insert(['name' => 'XCAR', 'system' => true, 'roles' => '[]', 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('users')->where('system', true)->delete();
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('system');
        });
    }
};

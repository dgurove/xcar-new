<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Подтверждение «Себе» (08.12.2026, владелец: «подтверждение на себя, чтобы висело одним из подтверждений с возможностью принять»):
 * `bids.ours` — берём мы сами, `user_id` — кто внёс. Живое «Себе» на предложение одно, у менеджеров — по одному на каждого, как было.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bids', function (Blueprint $t) {
            $t->boolean('ours')->default(false);
        });
        DB::statement('DROP INDEX IF EXISTS bids_one_active');
        DB::statement("CREATE UNIQUE INDEX bids_one_active ON bids (offer_id, user_id) WHERE state = 'active' AND NOT ours");
        DB::statement("CREATE UNIQUE INDEX bids_one_ours ON bids (offer_id) WHERE state = 'active' AND ours");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS bids_one_ours');
        DB::statement('DROP INDEX IF EXISTS bids_one_active');
        DB::statement("CREATE UNIQUE INDEX bids_one_active ON bids (offer_id, user_id) WHERE state = 'active'");
        Schema::table('bids', fn (Blueprint $t) => $t->dropColumn('ours'));
    }
};

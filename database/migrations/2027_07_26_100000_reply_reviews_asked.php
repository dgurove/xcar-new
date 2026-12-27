<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Вопрос поставщика показали менеджеру (27.12.2026, `Offers\ReplyReview::ask`): письмо не закрыто, а ждёт его ответа — `state = asked`;
 * `asked_at` — когда показали, `back_at` — когда вернулось к нам (менеджер ответил или прошло 4 рабочих часа).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reply_reviews', function (Blueprint $t) {
            $t->timestamp('asked_at')->nullable();
            $t->timestamp('back_at')->nullable();
        });
    }

    public function down(): void
    {
        Illuminate\Support\Facades\DB::table('reply_reviews')->where('state', 'asked')->update(['state' => 'pending']);
        Schema::table('reply_reviews', fn (Blueprint $t) => $t->dropColumn(['asked_at', 'back_at']));
    }
};

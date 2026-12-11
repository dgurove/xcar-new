<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Показать менеджеру» из Telegram (11.12.2026, владелец: «чтобы не приходилось в CRM лезть», «редактор текста как в CRM, чтобы
 * лишнюю инфу не отправить»): что уйдёт менеджеру, пока сотрудник смотрит и правит текст в боте (`Offers\DiscloseDraft`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disclose_drafts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $t->foreignId('message_id')->constrained('mail_messages')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->jsonb('show')->nullable();
            $t->jsonb('lines')->nullable();
            $t->text('text')->nullable();
            $t->foreignId('step_id')->nullable()->constrained('workflow_exits')->nullOnDelete();
            $t->bigInteger('chat_id');
            $t->bigInteger('preview_id')->nullable();
            $t->string('state', 16)->default('draft');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disclose_drafts');
    }
};

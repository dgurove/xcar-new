<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * История поиска на сервере (18.12.2026, владелец выбрал по макету `notes/mockups/search-section-2026-12-18.html`): недавние
 * запросы и открытые из выдачи строки — свои у человека на каждом хосте, общие для телефона и ПК. До того жили в localStorage
 * браузера: у установленного приложения iPhone своё хранилище, пропадало с переустановкой, с ПК видно не было.
 * `kind` — `query` (запрос, `key` — он же строчными) или `hit` (строка выдачи, `key` — её адрес); `photo` — адрес кадра, что
 * человек видел в выдаче (файл отдаётся по своему праву), `icon` — силуэт типа ТС или смысл значка, `avatar` — люди кружком.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_recents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('surface', 16);
            $t->string('kind', 8);
            $t->string('key', 500);
            $t->string('title', 255);
            $t->string('sub', 255)->nullable();
            $t->string('href', 500)->nullable();
            $t->string('photo', 1000)->nullable();
            $t->string('icon', 40)->nullable();
            $t->timestamp('used_at');
            $t->unique(['user_id', 'surface', 'kind', 'key']);
            $t->index(['user_id', 'surface', 'kind', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_recents');
    }
};

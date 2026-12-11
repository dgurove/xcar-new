<?php

use App\Chats\File;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Размеры фото чата (11.12.2026, владелец: «фотки в мессенджерах почти без рамок, чип времени в углу фото — это же база»): пузырь
 * шириной фото и место под фото до загрузки (`File::size`). Прежние фото — по файлам на диске; нет файла — останутся без размеров.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_files', function (Blueprint $table) {
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
        });
        // Без возврата из замыкания: `each` останавливается на первом false (нет файла — не повод бросать остальные).
        File::query()->where('mime', 'like', 'image/%')->whereNull('width')->each(function (File $f): void {
            $f->measure() && $f->saveQuietly();
        });
    }

    public function down(): void
    {
        Schema::table('chat_files', function (Blueprint $table) {
            $table->dropColumn(['width', 'height']);
        });
    }
};

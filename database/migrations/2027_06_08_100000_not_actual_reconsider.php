<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// «Поставщику: не актуально» (06.12.2026, начальник): вместо «Спасибо.» — «Готовы рассмотреть повторно в случае уценки. Спасибо.»
// Только если текст не правили руками в настройках почты.
return new class extends Migration
{
    private const OLD = "Добрый день.\n\nПокупка ТС {{ car }} (VIN {{ vin }}, № убытка {{ claim_ref }}) для нас не актуальна.\n\nСпасибо.";

    private const NEW = "Добрый день.\n\nПокупка ТС {{ car }} (VIN {{ vin }}, № убытка {{ claim_ref }}) для нас не актуальна.\n\nГотовы рассмотреть повторно в случае уценки. Спасибо.";

    public function up(): void
    {
        DB::table('mail_templates')->where('name', 'Поставщику: не актуально')->where('body', self::OLD)->update(['body' => self::NEW, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('mail_templates')->where('name', 'Поставщику: не актуально')->where('body', self::NEW)->update(['body' => self::OLD, 'updated_at' => now()]);
    }
};

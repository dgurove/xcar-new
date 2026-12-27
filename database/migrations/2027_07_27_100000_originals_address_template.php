<?php

use App\Mail\Template;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Шаблон «Поставщику: адрес для оригиналов» — по метке, а не по названию (27.12.2026): переименовали бы его в настройках — завёлся бы
 * второй с прежним адресом. И заводится здесь, а не первым показом письма.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('mail_templates')->where('scope', 'offers')->where('name', 'Поставщику: адрес для оригиналов')->whereNull('attach')->update(['attach' => 'origaddr']);
        Template::originalsAddress();
    }

    public function down(): void
    {
        DB::table('mail_templates')->where('attach', 'origaddr')->update(['attach' => null]);
    }
};

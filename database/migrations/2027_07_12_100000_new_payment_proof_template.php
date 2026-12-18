<?php

use App\Mail\Template;
use Illuminate\Database\Migrations\Migration;

/** Шаблон «Поставщику: новый документ об оплате» (`Template::newProof`) — сразу, чтобы был виден в настройках почты. */
return new class extends Migration
{
    public function up(): void
    {
        Template::newProof();
    }

    public function down(): void {}
};

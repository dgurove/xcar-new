<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Сообщения менеджеру из письма поставщика (01.12.2026, `Template::MANAGER`): счёт и «договор готов» — наш текст по шаблону
 * вместо текста письма. Тексты владельца.
 */
return new class extends Migration
{
    public function up(): void
    {
        $texts = [
            'invoice' => ['Счёт поставщика', 'Счёт на оплату от {{ insurer }} во вложении. После оплаты нужно будет приложить документ об оплате'],
            'contract' => ['Договор готов', 'Договор готов к подписанию. Адрес: {{ signing_place }}. С собой нужен паспорт покупателя или нотариальная доверенность'],
        ];
        foreach ($texts as $key => [$name, $body]) {
            if (! DB::table('mail_templates')->where('kind', 'manager')->where('attach', $key)->exists()) {
                DB::table('mail_templates')->insert(['scope' => 'offers', 'kind' => 'manager', 'attach' => $key, 'name' => $name, 'body' => $body,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::table('mail_templates')->where('kind', 'manager')->delete();
    }
};

<?php

use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\PassTurnOnContract;
use Illuminate\Database\Migrations\Migration;

/**
 * Договор прямой сделки — пустой бланк, открыт менеджеру сразу (11.12.2026, владелец: «предлагать, но не навязывать»,
 * `DealContract::blank`). Идущие прямые сделки, что стояли на шаге подписанного договора ходом нашим (ждали «Отправить
 * менеджеру»), — ход менеджеру: часы, просьба шага и сообщение в чат (`PassTurnOnContract::shown`; не на том шаге — пропуск).
 */
return new class extends Migration
{
    public function up(): void
    {
        Deal::query()->where('scheme', DealScheme::OwnerDkp->value)->whereNull('closed_at')->whereNotNull('buyer_id')
            ->each(fn (Deal $deal) => PassTurnOnContract::shown($deal));
    }

    public function down(): void {}
};

<?php

use App\Offers\ContractEdit;
use App\Offers\DealContract;
use Illuminate\Database\Migrations\Migration;

/**
 * Договор собирается сразу в Word (18.12.2026, `Offers\Dkp\Contract`): отпечаток исправленного договора (`edited_base`) теперь по
 * разметке Word, а не прежнего HTML. Исправленные, у которых пометки «данные сделки менялись после заполнения» не было, получают
 * отпечаток нового вида — пометка не загорается от одной смены сборщика. У кого она горела до выкладки (сверено на проде 18.12.2026
 * в 19:05 по Москве прежним кодом), остаются с прежним отпечатком — пометка горит, как горела; приложенные после сверки (`edited_at`
 * позже `CHECKED`) — свежие, им новый отпечаток при любом раскладе.
 */
return new class extends Migration
{
    private const STALE = [361, 379, 428, 515, 366, 151, 47, 265, 65, 114, 375, 46, 355, 283, 480, 350, 349, 244, 393, 419, 387, 230, 154,
        370, 365, 227, 313, 377, 481, 346, 531, 222, 362, 171, 476, 562, 429, 369, 257, 49, 48, 158, 529];

    /** Когда сверяли (время приложения — Москва). */
    private const CHECKED = '2026-12-18 19:00:00';

    public function up(): void
    {
        DealContract::query()->whereNotNull('edited_at')->whereNotNull('edited_base')
            ->where(fn ($q) => $q->whereNotIn('deal_id', self::STALE)->orWhere('edited_at', '>', self::CHECKED))->with('deal')
            ->each(function (DealContract $c) {
                if ($c->deal) {
                    DealContract::whereKey($c->id)->update(['edited_base' => ContractEdit::fingerprint($c->deal)]);
                }
            });
    }

    public function down(): void {}
};

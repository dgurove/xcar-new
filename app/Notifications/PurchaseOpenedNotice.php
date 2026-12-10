<?php

namespace App\Notifications;

use App\Purchases\Purchase;
use App\Support\Ago;
use App\Support\Plural;
use App\Users\User;

/**
 * Открыта закупка (10.12.2026, владелец: «важно, чтобы менеджеры заметили и проставили свои оценки, важна оценка каждого»,
 * «пушей накидать и в Telegram написать»): лента, пуш и Telegram, каждому — сколько ТС ждут именно его цены (запреты по типам,
 * цены, перенесённые из прошлой закупки); ссылка — сразу на машины без его цены.
 */
final class PurchaseOpenedNotice extends Notice
{
    public function __construct(private Purchase $purchase) {}

    public function label(): string
    {
        return 'Оптовая закупка';
    }

    public function title(): string
    {
        return 'Новая оптовая закупка';
    }

    public function text(): ?string
    {
        return 'Нужна оценка каждого менеджера'.$this->until();
    }

    public function textFor(?User $user): ?string
    {
        $n = $user ? Purchase::siteNumbers($user) : null;
        if (! $n || $n['left'] === 0) {
            return self::glue($this->text());
        }
        $cars = $n['left'].' '.Plural::of($n['left'], ['ТС ждёт', 'ТС ждут', 'ТС ждут']).' оценки';
        $rest = $n['left'] < $n['total'] ? ', остальные оценены по прошлой закупке' : ', важна оценка каждого менеджера';

        return self::glue($cars.$rest.$this->until());
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => [$this->text()], 'button' => 'Проставить оценки'];
    }

    public function telegramFor(User $user): ?array
    {
        return ['title' => $this->title(), 'lines' => [$this->textFor($user), 'Раздел «Закупка» внизу экрана'], 'button' => 'Проставить оценки'];
    }

    public function href(): string
    {
        return "/purchases/{$this->purchase->number}?preset=none";
    }

    public function category(): string
    {
        return 'purchases';
    }

    private function until(): string
    {
        return $this->purchase->offers_close_at ? ', цены до '.Ago::day($this->purchase->offers_close_at, true) : '';
    }
}

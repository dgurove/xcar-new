<?php

namespace App\Notifications;

use App\Chats\Chat;
use App\Offers\PriceTalk;
use App\Support\Money;
use App\Telegram\Text;

/**
 * Менеджеру: новая цена его сделки (28.12.2026, `PriceTalk`) — спросили, предложили, согласовали или оставили прежнюю. Событие
 * заголовком, ТС строкой ниже; ведёт в чат, там и кнопки. Вопрос и наша цена — важные: ход его. Ответили раньше доставки — не шлём.
 */
final class PriceTalkNotice extends Notice
{
    public function __construct(private PriceTalk $talk, private string $state) {}

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return PriceTalk::whereKey($this->talk->id)->value('state') === $this->state && parent::shouldSend($notifiable, $channel);
    }

    private function his(): bool
    {
        return in_array($this->state, [PriceTalk::ASKED, PriceTalk::OFFERED], true);
    }

    public function label(): string
    {
        return 'Новая цена сделки';
    }

    public function title(): string
    {
        return match ($this->state) {
            PriceTalk::ASKED => 'Какую цену предлагает покупатель?',
            PriceTalk::OFFERED => ($this->talk->manager_price ? 'Контрпредложение ' : 'Предлагаем ').Money::rub($this->talk->price),
            PriceTalk::DONE => 'Цена '.Money::rub($this->talk->price).' согласована',
            default => 'Цена остаётся '.Money::rub($this->talk->amount_was),
        };
    }

    public function text(): ?string
    {
        return $this->talk->offer->titleWithYear();
    }

    public function href(): string
    {
        $chat = $this->talk->chat();

        return $chat ? Chat::path($chat->id) : $this->talk->deal->href();
    }

    public function offerNumber(): ?int
    {
        return $this->talk->offer->number;
    }

    public function category(): string
    {
        return 'deals';
    }

    public function critical(): bool
    {
        return $this->his();
    }

    public function important(): bool
    {
        return true;
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => Text::lines($this->talk->offer, $this->text()),
            'button' => $this->state === PriceTalk::ASKED ? 'Назвать цену' : ($this->his() ? 'Ответить' : 'Открыть чат')];
    }

    /** Цена — в теме «Подтверждения и цена» (`Categories::topics`). */
    public function topic(): string
    {
        return 'bids';
    }
}

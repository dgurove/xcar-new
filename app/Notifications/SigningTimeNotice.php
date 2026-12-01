<?php

namespace App\Notifications;

use App\Offers\Deal;
use App\Offers\Signing;
use App\Telegram\Text;

/**
 * Менеджеру: когда покупатель сможет подписать договор (11.11.2026, `Offers\Actions\AskSigningTime`) — как только поставщик начал
 * готовить договор, чтобы на «договор готов» сразу написать ему про время. Ссылка — на шаг сделки с днями.
 */
final class SigningTimeNotice extends Notice
{
    public function __construct(private Deal $deal) {}

    /** Ответил раньше, чем дошла очередь, — не шлём. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $deal = Deal::find($this->deal->id);

        return $deal && Signing::wishDue($deal) && parent::shouldSend($notifiable, $channel);
    }

    public function label(): string
    {
        return 'Когда покупатель подпишет договор';
    }

    public function title(): string
    {
        return 'В какой день покупатель сможет подписать договор? № '.$this->deal->offer->number;
    }

    /** Без пояснения (18.11.2026, владелец: «описания убери везде»): заголовок — сам вопрос. */
    public function text(): ?string
    {
        return null;
    }

    public function href(): string
    {
        return $this->deal->href().'#step';
    }

    public function offerNumber(): ?int
    {
        return $this->deal->offer->number;
    }

    public function category(): string
    {
        return 'deals';
    }

    public function important(): bool
    {
        return true;
    }

    public function toTelegram(): ?array
    {
        return ['title' => 'В какой день покупатель сможет подписать договор: '.$this->deal->offer->titleWithYear(),
            'lines' => Text::lines($this->deal->offer),
            'button' => 'Выбрать день'];
    }

    public function speaksRoute(): bool
    {
        return true;
    }
}

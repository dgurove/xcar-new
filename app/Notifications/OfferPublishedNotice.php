<?php

namespace App\Notifications;

use App\Telegram\Text;
use App\Offers\Offer;
use App\Support\Ago;
use App\Support\Money;
use App\Telegram\Offers\Subscriber;
use App\Users\User;

/** «Открыты только Вам» (`NotifyViewers::solo`) — сразу, мимо пачки «Опубликовано N». */
final class OfferPublishedNotice extends Notice
{
    public function __construct(private Offer $offer) {}

    public function label(): string
    {
        return 'Открыто персонально';
    }

    public function title(): string
    {
        return 'Новое предложение '.$this->offer->titleWithYear();
    }

    /**
     * Срок — «только вам до …», если машина открыта ему эксклюзивом (19.12.2026, Роман по Hongyan 908: в уведомлении было «приём
     * подтверждений до 28.12», и он думал, что у него 10 дней, а «только ему» кончилось 19.12); иначе — общий срок приёма.
     */
    public function text(): ?string
    {
        if (! $this->offer->asking_price) {
            return null;
        }
        $only = \App\Offers\Exclusive::running($this->offer)->max('exclusive_until')
            ?? ($this->offer->first_look_until?->isFuture() ? $this->offer->first_look_until : null);

        return Money::plain($this->offer->asking_price).', '.($only
            ? 'только вам до '.Ago::at($only, true, words: false).', потом всем'
            : 'приём подтверждений до '.Ago::day($this->offer->bids_close_at, true));
    }

    public function href(): string
    {
        return "/offers/{$this->offer->number}";
    }

    public function offerNumber(): ?int
    {
        return $this->offer->number;
    }

    public function category(): string
    {
        return 'offers';
    }

    /** Новое в Telegram с 21.10.2026 (владелец), кроме подписчика бота предложений: тот пишет о нём сам. */
    public function via(User $user): array
    {
        $via = parent::via($user);

        return in_array(TelegramChannel::class, $via, true) && Subscriber::subscribed($user)
            ? array_values(array_diff($via, [TelegramChannel::class])) : $via;
    }

    /** Карточка и пуш уходят сами, как прежде: Telegram — не повод висеть до нажатия. */
    public function important(): bool
    {
        return false;
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => array_values(array_filter([$this->text(), $this->offer->number ? Text::tag($this->offer) : null])), 'button' => 'Посмотреть'];
    }

    public function telegramSubject(): ?string
    {
        return self::offerSubject($this->offer->id);
    }

    protected function visibleOffer(): ?Offer
    {
        return $this->offer;
    }
}

<?php

namespace App\Notifications;

use App\Offers\Offer;
use App\Support\Ago;
use App\Support\Money;
use App\Telegram\Text;
use Carbon\CarbonInterface;

/**
 * «Только вам» кончается через сутки, а подтверждения нет (`RemindExclusiveEnding`; 19.12.2026, Роман по Hongyan 908 2612145551:
 * думал, что у него 10 дней — до общего конца приёма, — а эксклюзив за оценку кончился, и машина ушла всем; владелец: «с
 * напоминанием везде, чтобы точно не забыл»). Лента, пуш и Telegram, громко; одно на эксклюзив.
 */
final class ExclusiveEndingNotice extends Notice
{
    public function __construct(private Offer $offer, private CarbonInterface $until) {}

    public function label(): string
    {
        return 'Только вам, сутки до конца';
    }

    public function title(): string
    {
        return 'Только вам ещё сутки';
    }

    public function text(): ?string
    {
        return implode(', ', array_filter([$this->offer->titleWithYear(), $this->offer->asking_price ? Money::plain($this->offer->asking_price) : null]));
    }

    /** Когда кончается — своей строкой в Telegram. */
    private function when(): string
    {
        return 'До '.Ago::at($this->until, true, words: false).', потом машину увидят все менеджеры';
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

    public function important(): bool
    {
        return true;
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => array_values(array_filter([$this->text(), $this->when(), $this->offer->number ? Text::tag($this->offer) : null])), 'button' => 'Посмотреть'];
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

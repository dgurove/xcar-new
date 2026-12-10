<?php

namespace App\Notifications;

use App\Support\Money;

/** Оценку менеджера взяли ценой продажи — тихо, строкой в ленте. */
final class EstimateTakenNotice extends EstimateNotice
{
    public function label(): string
    {
        return 'Оценку взяли';
    }

    public function title(): string
    {
        return ($this->estimate->isCorrection() ? 'Цену ' : 'Оценку ').Money::rub($this->estimate->amount).' взяли';
    }

    public function text(): ?string
    {
        return $this->estimate->offer->titleWithYear();
    }

    public function critical(): bool
    {
        return false;
    }

    public function quiet(): bool
    {
        return true;
    }

    public function telegramSubject(): ?string
    {
        return null;
    }
}

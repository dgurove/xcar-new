<?php

namespace App\Offers\Debts;

use App\Offers\Deal;
use Carbon\CarbonInterface;

/**
 * Долг менеджера по сделке (01.12.2026, владелец: «долг — это действие, которое мы ждём от менеджера, из-за которого сделка слишком
 * долго висит»): что ждём (`key`), отпечаток ожидания (`anchor`), что сделать его словами (`task`) и с какого времени ждём.
 * Считает `ManagerDebts`.
 */
final class Debt
{
    /** Ход сделки ждёт менеджера: просьба шага, переоценка, доп. просьба, реквизиты, подписание. */
    public const STEP = 'step';

    /** Оплата подбора: гаснет только деньгами (владелец 01.12.2026: «когда Андрей подтвердит»). */
    public const FEE = 'fee';

    /** Оплата счёта за ТС: тоже только деньгами. */
    public const CAR = 'car';

    /** Оригиналы документов у менеджера (`Original::waitsManager`). */
    public const ORIGINALS = 'originals';

    public function __construct(
        public readonly Deal $deal,
        public readonly string $key,
        public readonly string $anchor,
        public readonly string $task,
        public readonly ?CarbonInterface $since,
        // Оплата заявлена («Оплатил наличными», документ об оплате), ждёт нашей проверки: заморозку не снимает.
        public readonly bool $checking = false,
    ) {}

    /** Оплата — гаснет только деньгами, а не ходом шага. */
    public function paid(): bool
    {
        return in_array($this->key, [self::FEE, self::CAR], true);
    }
}

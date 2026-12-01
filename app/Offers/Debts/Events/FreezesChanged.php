<?php

namespace App\Offers\Debts\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Заморозки менеджера поменялись (01.12.2026, `Offers\Debts`): поставили (`FreezeAccess`), сняли руками (`LiftFreeze`) или сами
 * (`SettleFreezes`). Шлют после коммита; менеджеру — лёд появляется или тает на открытых страницах (`Live\PublishLiveUpdates`).
 */
final class FreezesChanged
{
    use Dispatchable;

    /** Страницы менеджера, где виден лёд. */
    public const PATHS = ['/offers', '/deals', '/gallery', '/'];

    public function __construct(public int $managerId, public bool $frozen) {}
}

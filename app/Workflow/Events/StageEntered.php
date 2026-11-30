<?php

namespace App\Workflow\Events;

use App\Offers\Deal;
use App\Offers\Offer;
use App\Users\User;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Events\Dispatchable;

final class StageEntered
{
    use Dispatchable;

    public function __construct(
        public Offer $offer,
        public Track $track,
        public ?Stage $from,
        public Stage $to,
        public ?Outcome $exit = null,
        public ?User $by = null,
        public ?Deal $deal = null,
        public ?int $letter = null,   // шаг сдвинул админ, показывая письмо менеджеру (`Disclose`): менеджеру пишет оно само
        public bool $quiet = false,   // «Уже продана…» закрыла давно проданную (`MarkSoldDeal`): менеджеру и сотрудникам ничего
        public bool $handover = false, // переприём на том же этапе (`Give::handOver`, 25.11.2026): новому менеджеру — как при входе
        public bool $back = false,     // откат («Отменить шаг», «Вернуть на этот шаг»): слушатели не проходят шаг заново сами
    ) {}
}

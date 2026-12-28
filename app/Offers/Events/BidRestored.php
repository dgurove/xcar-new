<?php

namespace App\Offers\Events;

use App\Offers\Bid;
use App\Users\User;
use Illuminate\Foundation\Events\Dispatchable;

/** Отклонённое подтверждение снова ждёт (`Actions\RestoreBid`): экраны перечитываются, менеджеру не пишем. */
final class BidRestored
{
    use Dispatchable;

    public function __construct(public readonly Bid $bid, public readonly ?User $by = null) {}
}

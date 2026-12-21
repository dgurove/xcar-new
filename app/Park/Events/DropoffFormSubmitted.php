<?php

namespace App\Park\Events;

use App\Park\Pass;
use Illuminate\Foundation\Events\Dispatchable;

/** Собственник отправил анкету на сдачу (21.12.2026): пропуск заведён, страховой ушло, кто привезёт. */
final class DropoffFormSubmitted
{
    use Dispatchable;

    public function __construct(public Pass $pass) {}
}

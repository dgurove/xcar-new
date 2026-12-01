<?php

namespace App\Logistics\Events;

use App\Logistics\Transport;
use App\Users\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Поставщик написал о вывозе (`on`) или письмо разобрали (`on` = false: «Прочитано», ответили в ветку, вывоз сдвинулся).
 * Слушают живое обновление логистики и CRM.
 */
final class SupplierWrote
{
    use Dispatchable;

    public function __construct(public Transport $transport, public bool $on, public ?User $by = null) {}
}

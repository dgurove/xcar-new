<?php

namespace App\Billing\Requisites\Console;

use App\Billing\Requisites\Banks;
use Illuminate\Console\Command;

/** Справочник БИК ЦБ в `banks` (раз в сутки, `routes/console.php`). */
class ImportBanks extends Command
{
    protected $signature = 'banks:import';

    protected $description = 'Справочник БИК ЦБ: название банка и корр. счёт по БИК';

    public function handle(): int
    {
        $this->info('банков: '.Banks::import());

        return self::SUCCESS;
    }
}

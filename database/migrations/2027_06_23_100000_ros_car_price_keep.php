<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Счёт Р.О.С. по умолчанию — закупочная вверх до 50 000 (`Deal::rosCar`, 11.12.2026). У сделок, где счёт за ТС уже выставлен по
 * прежнему умолчанию (закупочная), оно вписывается — выставленное не плывёт.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            update deal_contracts c set car_price = d.cost, updated_at = now()
            from deals d
            where d.id = c.deal_id and d.scheme = 'ros' and d.cancelled_at is null and d.cost is not null and c.car_price is null
              and exists (select 1 from billing_invoices i where i.deal_id = d.id and i.direction = 'issued' and i.kind = 'sale'
                  and i.state in ('issued', 'paid'))
        SQL);
    }

    public function down(): void {}
};

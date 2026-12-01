<?php

namespace App\Billing\Acquiring;

use App\Billing\Invoice;
use App\Billing\Seller;

/**
 * Какой провайдер ведёт попытку: ЮKassa — карта, SberPay и СБП через неё; «Плати QR» Сбера — СБП напрямую, только счета ПРАЙМа
 * (QR выпущен на его счёт). Сводит, опрашивает и возвращает попытку тот, кто её завёл (`AcquiringPayment::provider`).
 */
final class Gateways
{
    public function __construct(private YooKassa $yookassa, private SberQr $sber) {}

    public function get(?string $name): Gateway
    {
        return $name === $this->sber->name() ? $this->sber : $this->yookassa;
    }

    public function for(AcquiringPayment $attempt): Gateway
    {
        return $this->get($attempt->provider);
    }

    /** СБП напрямую через Сбер для этого счёта; нет — СБП остаётся на странице ЮKassa. */
    public function sbp(Invoice $invoice): ?SberQr
    {
        return $invoice->seller === Seller::Prime && $this->sber->configured() ? $this->sber : null;
    }

    /** @return list<Gateway> подключённые */
    public function configured(): array
    {
        return array_values(array_filter([$this->yookassa, $this->sber], fn (Gateway $g) => $g->configured()));
    }
}

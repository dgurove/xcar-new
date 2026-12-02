<?php

namespace App\Billing\Acquiring;

use App\Billing\Invoice;
use App\Billing\Seller;

/**
 * Какой провайдер ведёт попытку: ЮKassa — карта и SberPay (с надбавкой); СБП — шлюз эквайринга Сбера (`SberEcom`), если
 * подключён, иначе «Плати QR» (`SberQr`), иначе QR-наклейка ПРАЙМа (`SbpLink`), только счета ПРАЙМа. Сводит, опрашивает и возвращает попытку тот, кто её завёл
 * (`AcquiringPayment::provider`).
 */
final class Gateways
{
    public function __construct(private YooKassa $yookassa, private SberEcom $ecom, private SberQr $sber, private SbpLink $link) {}

    public function get(?string $name): Gateway
    {
        return match ($name) {
            $this->ecom->name() => $this->ecom,
            $this->sber->name() => $this->sber,
            $this->link->name() => $this->link,
            default => $this->yookassa,
        };
    }

    public function for(AcquiringPayment $attempt): Gateway
    {
        return $this->get($attempt->provider);
    }

    /** СБП мимо ЮKassa для этого счёта; нет — СБП остаётся на странице ЮKassa. */
    public function sbp(Invoice $invoice): ?Gateway
    {
        if ($invoice->seller !== Seller::Prime) {
            return null;
        }

        return collect([$this->ecom, $this->sber, $this->link])->first(fn (Gateway $g) => $g->configured());
    }

    /** @return list<Gateway> подключённые */
    public function configured(): array
    {
        return array_values(array_filter([$this->yookassa, $this->ecom, $this->sber, $this->link], fn (Gateway $g) => $g->configured()));
    }
}

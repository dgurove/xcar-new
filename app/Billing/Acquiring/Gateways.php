<?php

namespace App\Billing\Acquiring;

use App\Billing\Invoice;
use App\Billing\Seller;

/**
 * Какой провайдер ведёт способ `/pay` (`pick`) и попытку (`for`, по `AcquiringPayment::provider` — сводит, опрашивает и
 * возвращает её тот, кто завёл). Счета ПРАЙМа: СБП — шлюз эквайринга Сбера (`SberEcom`), если подключён, иначе «Плати QR»
 * (`SberQr`), иначе QR-наклейка ПРАЙМа (`SbpLink`); SberPay и карта — шлюз Сбера, если способ в `xcar.sber_ecom.ways`
 * (05.12.2026); ЮKassa — своей строкой (карта без шлюза Сбера — тоже она).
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

    /**
     * Кто ведёт способ `/pay` для этого счёта: `sbp`, `sberpay`, `card`, `yookassa`; способа нет — null. Карта без шлюза
     * Сбера — ЮKassa (тогда отдельной строки ЮKassa на `/pay` нет).
     */
    public function pick(Invoice $invoice, string $way): ?Gateway
    {
        $sber = $invoice->seller === Seller::Prime;
        $yookassa = $this->yookassa->configured() ? $this->yookassa : null;

        return match ($way) {
            'sbp' => $this->sbp($invoice),
            'sberpay' => $sber && $this->ecom->offers('sberpay') ? $this->ecom : null,
            'card' => $sber && $this->ecom->offers('card') ? $this->ecom : $yookassa,
            'yookassa' => $yookassa,
            default => null,
        };
    }

    /** Можно ли платить по ссылке онлайн: кнопки ссылок в CRM и у менеджера. */
    public function online(): bool
    {
        return $this->yookassa->configured() || $this->ecom->offers('card');
    }

    /** СБП мимо ЮKassa для этого счёта; нет — СБП остаётся на странице ЮKassa. */
    public function sbp(Invoice $invoice): ?Gateway
    {
        if ($invoice->seller !== Seller::Prime) {
            return null;
        }

        // Шлюз — если СБП в его `ways` (включают по одному способу), иначе «Плати QR», иначе наклейка.
        return $this->ecom->offers('sbp') ? $this->ecom : collect([$this->sber, $this->link])->first(fn (Gateway $g) => $g->configured());
    }

    /** @return list<Gateway> подключённые */
    public function configured(): array
    {
        return array_values(array_filter([$this->yookassa, $this->ecom, $this->sber, $this->link], fn (Gateway $g) => $g->configured()));
    }
}

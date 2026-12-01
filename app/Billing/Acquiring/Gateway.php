<?php

namespace App\Billing\Acquiring;

/** Провайдер эквайринга: ЮKassa (карта, SberPay, СБП) и «Плати QR» Сбера (СБП напрямую, `SberQr`); какой у попытки — `Gateways`. */
interface Gateway
{
    public function name(): string;

    public function configured(): bool;

    /** Сколько живёт страница оплаты (QR), прежде чем «Оплатить» заведёт новую попытку. */
    public function freshMinutes(): int;

    public function create(PayLink $link, float $amount, string $returnUrl): Checkout;

    public function fetch(string $id): Checkout;

    /** @return array{id: string, status: string} возврат у провайдера; «pending» — ещё не вернули */
    public function refund(AcquiringPayment $attempt, float $amount): array;

    /** @return array{id: string, status: string, payment_id: string} */
    public function fetchRefund(string $id): array;
}

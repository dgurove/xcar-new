<?php

namespace App\Billing\Acquiring;

/** Провайдер эквайринга: ЮKassa (карта, SberPay, СБП), «Плати QR» Сбера (`SberQr`) и СБП по QR-наклейке (`SbpLink`); какой у попытки — `Gateways`. */
interface Gateway
{
    public function name(): string;

    public function configured(): bool;

    /** Бьёт ли провайдер чек сам (ЮKassa); нет — чек кассой Эвотор (`Receipts\Actions\Fiscalize`). */
    public function receipts(): bool;

    /** Сколько живёт страница оплаты (QR), прежде чем «Оплатить» заведёт новую попытку. */
    public function freshMinutes(): int;

    public function create(PayLink $link, float $amount, string $returnUrl): Checkout;

    public function fetch(string $id): Checkout;

    /** @return array{id: string, status: string} возврат у провайдера; «pending» — ещё не вернули */
    public function refund(AcquiringPayment $attempt, float $amount): array;

    /** @return array{id: string, status: string, payment_id: string} */
    public function fetchRefund(string $id): array;
}

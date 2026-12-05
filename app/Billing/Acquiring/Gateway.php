<?php

namespace App\Billing\Acquiring;

/**
 * Провайдер эквайринга: шлюз Сбера (`SberEcom`: СБП, карта, SberPay), ЮKassa (её страница: карта, SberPay, T-Pay, Alfa Pay, СБП),
 * «Плати QR» Сбера (`SberQr`) и СБП по QR-наклейке (`SbpLink`); какой у попытки — `Gateways`.
 */
interface Gateway
{
    public function name(): string;

    public function configured(): bool;

    /** Бьёт ли провайдер чек сам (ЮKassa); нет — чек кассой Эвотор (`Receipts\Actions\Fiscalize`). */
    public function receipts(): bool;

    /** Сколько живёт страница оплаты (QR), прежде чем «Оплатить» заведёт новую попытку. */
    public function freshMinutes(): int;

    /**
     * Новый платёж на сумму счёта `$amount` (надбавку способа провайдер добавляет сам, `Surcharge`). `$via` — вид заказа:
     * `sbp` (QR СБП) или `card` (страница оплаты картой; у шлюза Сбера тот же заказ платят и SberPay).
     */
    public function create(PayLink $link, float $amount, string $returnUrl, string $via = 'card'): Checkout;

    public function fetch(string $id): Checkout;

    /** @return array{id: string, status: string} возврат у провайдера; «pending» — ещё не вернули */
    public function refund(AcquiringPayment $attempt, float $amount): array;

    /** @return array{id: string, status: string, payment_id: string} */
    public function fetchRefund(string $id): array;
}

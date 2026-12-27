<?php

namespace App\Billing\Acquiring\Actions;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\Checkout;
use App\Billing\Acquiring\Gateways;
use App\Billing\Acquiring\PayLinkState;
use App\Billing\Acquiring\PayMethod;
use App\Billing\Actions\IssueFeeContract;
use App\Billing\Actions\RecordPayment;
use App\Billing\Events\OnlinePaymentTrouble;
use App\Billing\Events\PaidOnline;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\PaymentSource;
use App\Billing\Receipts\Actions\Fiscalize;
use App\Telegram\Jobs\NotifyOwner;
use App\Telegram\Messages\ReceiptState;
use App\Billing\Robot;
use Illuminate\Support\Facades\DB;

/**
 * Свести попытку с провайдером: статус берём только у него (уведомлению не верим — перечитываем по API).
 * Успешная и ещё не учтённая — оплата счёта от имени робота, источник «Эквайринг», ссылка оплачена.
 * Повтор уведомления или опроса ничего не задвоит: попытка под замком, учтённая пропускается.
 * Счёт закрыли раньше иначе, целиком или частью, — в счёт ложится остаток, остальное — переплата к возврату.
 * Перемены, о которых должен узнать человек, — `OnlinePaymentTrouble`: банк отклонил (бросил оплату — не повод),
 * переплата, чек не пробился. Каждая — один раз: по переходу статуса, а не по самому статусу.
 * Провайдер без своих чеков (Сбер, СБП по наклейке) или ЮKassa, не заведшая чек: оплата счёта — приход кассой Эвотор (`Fiscalize`),
 * один раз — при записи оплаты.
 */
final class SettleAcquiring
{
    public function __construct(private Gateways $gateways, private RecordPayment $record, private EnsurePayLink $ensure, private Fiscalize $fiscalize) {}

    public function __invoke(AcquiringPayment $attempt, ?Checkout $fresh = null): AcquiringPayment
    {
        $fresh ??= $this->gateways->for($attempt)->fetch($attempt->external_id);
        $paid = null;
        $trouble = [];
        $wasPaid = true;
        $receipt = null;
        $own = $this->gateways->for($attempt)->receipts();
        $attempt = DB::transaction(function () use ($attempt, $fresh, &$paid, &$trouble, &$wasPaid, &$receipt, $own) {
            $attempt = AcquiringPayment::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $was = $attempt->only(['status', 'receipt_status']);
            $wasPaid = $was['status'] === 'succeeded';
            $attempt->update([
                'status' => $fresh->status, 'cancel_reason' => $fresh->cancelReason ?? $attempt->cancel_reason, 'income_amount' => $fresh->income,
                'method' => $fresh->method ?? $attempt->method, 'receipt_status' => $fresh->receipt ?? $attempt->receipt_status, 'payload' => $fresh->raw, 'checked_at' => now(),
            ]);
            if ($was['status'] !== 'canceled' && $fresh->status === 'canceled' && ! in_array($fresh->cancelReason, ['expired_on_confirmation', 'canceled_by_merchant', null], true)) {
                $trouble[] = 'declined';
            }
            if ($was['receipt_status'] !== 'canceled' && $fresh->receipt === 'canceled') {
                $trouble[] = 'receipt';
            }
            // Чек бьёт сам провайдер (ЮKassa) — исход владельцу (`ReceiptState`); чек кассы Эвотор пишет `Fiscalize`.
            if ($own && $was['receipt_status'] !== $fresh->receipt && in_array($fresh->receipt, ['succeeded', 'canceled'], true)) {
                $receipt = $fresh->receipt === 'succeeded' ? 'done' : 'fail';
            }
            if ($fresh->status !== 'succeeded' || $attempt->payment_id) {
                return $attempt;
            }
            $link = $attempt->link()->lockForUpdate()->first();
            $invoice = Invoice::withoutGlobalScope('demo')->find($link->invoice_id);
            // Страницу банка открыли до счёта-договора, а заплатили после (27.12.2026): деньги — за подбор по ссылке, счёт-договор гаснет,
            // иначе его закрыл бы чужой платёж, а плательщику по счёту ушёл бы акт.
            if ($invoice->isFeeContract() && IssueFeeContract::reversible($invoice)) {
                $invoice = app(IssueFeeContract::class)->toLink($invoice, Robot::user());
                $link->update(['invoice_id' => $invoice->id]);
            }
            // Надбавка за карту и копейки СБП в счёт не ложатся.
            $base = round($fresh->amount - $attempt->surcharge, 2);
            $amount = round(min($base, $invoice->remaining()), 2);
            if ($invoice->state !== InvoiceState::Issued || $amount <= 0) {
                // Счёт уже закрыт иначе: всё заплаченное — переплата. Отмечаем `applied` нулём один раз — повтор не позовёт снова.
                if ($was['status'] !== 'succeeded') {
                    $trouble[] = 'overpaid';
                }

                return $attempt;
            }
            $payment = ($this->record)($invoice, Robot::user(), $amount, now(), PaymentSource::Acquiring, $attempt->external_id,
                'По ссылке '.PayMethod::label($fresh->method).($link->payer_name || $link->payer_user_id ? ', платил '.$link->payerLabel() : ''));
            $attempt->update(['payment_id' => $payment->id, 'applied' => $amount]);
            $link->update(['state' => PayLinkState::Paid, 'paid_at' => now(), 'payment_id' => $payment->id, 'payer_email' => $link->receiptEmail(), 'checkout_email' => null]);
            $paid = [$link, $payment];
            if ($amount < $base - 0.005) {
                $trouble[] = 'overpaid';
            }

            return $attempt;
        });
        // Деньги пришли — чек нужен, даже если счёт закрыли раньше иначе и оплаты по нему нет (переплата). ЮKassa чек не
        // завела (`receipt_registration` нет: фискализация магазина выключена, 11.12.2026 SberPay 145 070 ₽ ушёл без чека) — тоже касса.
        if (! $wasPaid && $attempt->succeeded() && (! $own || $fresh->receipt === null)) {
            $this->fiscalize->sell($paid[1] ?? null, $attempt->amount, $attempt);
        }
        if ($paid) {
            PaidOnline::dispatch(...$paid);
            // Заплатили часть (лимит одного платежа) — на остаток сразу следующая ссылка; `KeepPayLink` на оплату
            // сработал ещё внутри транзакции, когда эта ссылка была открыта.
            ($this->ensure)(Invoice::withoutGlobalScope('demo')->find($paid[1]->invoice_id));
        }
        foreach ($trouble as $what) {
            OnlinePaymentTrouble::dispatch($attempt, $what);
        }
        if ($receipt) {
            NotifyOwner::dispatch(new ReceiptState($attempt, $receipt));
        }

        return $attempt;
    }
}

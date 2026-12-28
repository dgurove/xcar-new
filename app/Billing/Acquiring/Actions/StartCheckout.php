<?php

namespace App\Billing\Acquiring\Actions;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\Gateways;
use App\Billing\Acquiring\PayLink;
use App\Billing\InvoiceState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Плательщик нажал «Оплатить»: свежая незавершённая попытка того же провайдера и вида (`via`: QR СБП или страница карты) —
 * та же страница, иначе новая на сумму ссылки (или на остаток счёта, если часть уже закрыли иначе). Возвращает, куда
 * перейти; `attempt` — саму попытку (SberPay SDK нужен номер заказа шлюза).
 * Запрос к провайдеру — вне транзакции: медленная ЮKassa не держит замок ссылки и соединение с базой.
 * Повтор с тем же телом в получасовом окне ЮKassa узнаёт по ключу идемпотентности и отдаёт тот же платёж — строку
 * попытки находим по его id (`AcquiringPayment::adopt`). Почту для чека и имя, если их не знали при выставлении,
 * вводит сам плательщик на `/pay` — они пишутся в ссылку до запроса. `$way` — способ `/pay` (`Gateways::pick`: `sbp`,
 * `sberpay`, `card`, `yookassa`); QR Сбера живёт меньше (`freshMinutes`), и попытка переиспользуется только своего провайдера.
 */
final class StartCheckout
{
    public function __construct(private Gateways $gateways, private CancelPayLink $cancel) {}

    public function __invoke(PayLink $link, ?string $email = null, string $way = 'card'): string
    {
        return (string) $this->attempt($link, $email, $way)->confirmation_url;
    }

    public function attempt(PayLink $link, ?string $email = null, string $way = 'card'): AcquiringPayment
    {
        // Демо-кабинет для проверяющих: страница оплаты настоящая, а платёж по ней — нет, каким бы способом ни нажали.
        if ($link->invoice->is_demo) {
            throw ValidationException::withMessages(['link' => 'Оплата сейчас недоступна']);
        }
        $gateway = $this->gateways->pick($link->invoice, $way);
        if (! $gateway) {
            throw ValidationException::withMessages(['link' => 'Этот способ оплаты сейчас недоступен']);
        }
        $via = $way === 'sbp' ? 'sbp' : 'card';
        [$amount, $reuse] = DB::transaction(function () use ($link, $email, $gateway, $via) {
            $link = PayLink::whereKey($link->id)->lockForUpdate()->with('invoice')->firstOrFail();
            if (! $link->isOpen()) {
                throw ValidationException::withMessages(['link' => 'Ссылка '.mb_strtolower($link->state->label())]);
            }
            $invoice = $link->invoice;
            // Новая цена согласована, а деньги ещё не поделены (28.12.2026): по прежней сумме не платят.
            if (\App\Offers\PriceTalk::settling($invoice->deal)) {
                throw ValidationException::withMessages(['link' => 'Сумма обновляется']);
            }
            // Демо-кабинет для проверяющих: страница оплаты настоящая, а платёж по ней — нет.
            if ($invoice->is_demo) {
                throw ValidationException::withMessages(['link' => 'Оплата сейчас недоступна']);
            }
            $amount = round(min($link->amount, $invoice->remaining()), 2);
            if ($invoice->state !== InvoiceState::Issued || $amount <= 0) {
                ($this->cancel)($link);

                return [0, null];
            }
            // Введённая почта — только для этой оплаты (`checkout_email`), в почту ссылки — лишь при оплате (`SettleAcquiring`).
            $link->fill(array_filter(['checkout_email' => mb_strtolower(trim((string) $email)) ?: null]));
            if (! filter_var((string) $link->receiptEmail(), FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['email' => 'Нужна почта: на неё придёт чек']);
            }
            $link->save();
            $fresh = $link->attempts()->where('provider', $gateway->name())->where('via', $via)->where('status', 'pending')
                ->whereRaw('amount - surcharge = ?', [$amount])->where('created_at', '>', now()->subMinutes($gateway->freshMinutes()))->whereNotNull('confirmation_url')->latest('id')->first();

            return [$amount, $fresh];
        });
        if ($amount <= 0) {
            throw ValidationException::withMessages(['link' => 'Счёт уже оплачен']);
        }
        if ($reuse) {
            return $reuse;
        }
        $checkout = $gateway->create($link->fresh('invoice'), $amount, $link->url().'?back=1', $via);
        $attempt = AcquiringPayment::adopt($checkout, $gateway->name(), $link, $via);
        if (! $checkout->url || ! $attempt) {
            throw new RuntimeException($gateway->name().' не дал страницу оплаты для '.$checkout->id.' ('.$checkout->status.')');
        }
        if ($attempt->via === null) {
            $attempt->update(['via' => $via]);
        }
        $link->update(['error' => null, 'error_at' => null]);

        return $attempt;
    }
}

<?php

namespace App\Telegram\Messages;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\PayMethod;
use App\Billing\Invoice;
use App\Garage\Car;
use App\Notifications\PaymentLines;
use App\Support\Money;
use App\Support\Surface;
use App\Telegram\Text;

/**
 * Оплата по ссылке — владельцу: оплачено, переплата к возврату, чек не пробился. Машина в заголовке, ниже сумма, счёт и
 * менеджер; кнопка — счёт в CRM, где ссылка, попытки и «Вернуть».
 */
final class OnlinePayment extends Message
{
    public function __construct(private AcquiringPayment $attempt, private string $what) {}

    public function offer(): ?\App\Offers\Offer
    {
        return $this->attempt->link?->invoice?->deal?->offer;
    }

    private function invoice(): Invoice
    {
        return $this->attempt->link->invoice;
    }

    protected function title(): string
    {
        $i = $this->invoice();
        $offer = $i->deal?->offer ?? Car::ofInvoice($i)?->offer;
        $head = match ($this->what) {
            'overpaid' => 'Переплата по ссылке, нужно вернуть',
            'receipt' => 'Чек по оплате не пробился',
            default => 'Пришла оплата '.PaymentLines::forWhat($i).' '.Money::rub($this->attempt->amount),
        };

        return $head.($offer ? ' '.$offer->titleWithYear() : '');
    }

    protected function lines(): array
    {
        $a = $this->attempt;
        $i = $this->invoice();
        $offer = $i->deal?->offer ?? Car::ofInvoice($i)?->offer;
        // Пришли деньги — кто → кому, как и что со счётом (22.12.2026), сумма и за что — в заголовке.
        if ($this->what === 'paid') {
            return Text::lines($offer, ...PaymentLines::route($i), ...['По ссылке '.PayMethod::label($a->method).($i->isDocument() ? '' : ', '.PaymentLines::rest($i)),
                PaymentLines::invoice($i), PaymentLines::manager($i)]);
        }
        $sum = $this->what === 'overpaid' ? Money::rub($a->overpaid()).' сверх счёта' : Money::rub($a->amount).' '.PayMethod::label($a->method);

        return Text::lines($offer, $sum, $i->nounWithParty(), PaymentLines::managerOf($i->deal));
    }

    protected function decisions(): array
    {
        return [];
    }

    protected function link(): array
    {
        return ['text' => 'Счёт в CRM', 'url' => Surface::Crm->url(\App\Http\Admin\MoneyController::url($this->invoice()))];
    }
}

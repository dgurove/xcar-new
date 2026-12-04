<?php

namespace App\Telegram\Messages;

use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Garage\Car;
use App\Support\Ago;
use App\Support\Money;
use App\Support\Surface;
use App\Telegram\Text;
use App\Users\User;

/** Менеджер сообщил об оплате счёта: кто, сколько, платёжка; «Поступило» подтверждает одним нажатием. */
final class PaymentClaimed extends Message
{
    public function __construct(private Payment $payment, private ?User $by = null) {}

    public function offer(): ?\App\Offers\Offer
    {
        return $this->payment->invoice?->deal?->offer;
    }

    protected function title(): string
    {
        $i = $this->payment->invoice;
        $offer = $i->deal?->offer ?? Car::ofInvoice($i)?->offer;

        // Документ за менеджера приложил сотрудник (05.12.2026) — его имя, а не «менеджер сообщил».
        $who = $this->by && $i->deal && $this->by->id !== $i->deal->buyer_id
            ? $this->by->shortName().' приложил документ об оплате за менеджера'
            : ($i->deal?->buyer?->name ?? $i->party->name).' сообщил об оплате';

        return $who.($offer ? ': '.$offer->titleWithYear() : '');
    }

    protected function lines(): array
    {
        $p = $this->payment;
        $i = $p->invoice;

        return Text::lines($i->deal?->offer ?? Car::ofInvoice($i)?->offer,
            Money::rub($p->amount).($p->source === PaymentSource::Cash ? ' наличными' : '').' от '.Ago::day($p->paid_at).($p->refNumber() ? ', п/п № '.$p->refNumber() : '').($p->slip() ? ', документ об оплате приложен' : ''),
            $i->nounWithParty());
    }

    protected function decisions(): array
    {
        // Проверяем не мы (ПРАЙМ — выписка, Р.О.С. без документа об оплате, `Payment::staffChecks`) — без кнопки.
        return $this->payment->staffChecks() ? [['text' => 'Поступила', 'callback_data' => 'claim:'.$this->payment->id.':ok']] : [];
    }

    protected function link(): array
    {
        // Гаражный счёт живёт на машине в гараже: в «Деньгах» CRM только счета сделок.
        if ($car = Car::ofInvoice($this->payment->invoice)) {
            return ['text' => 'ТС в CRM', 'url' => $car->crmUrl()];
        }

        return ['text' => 'Счёт в CRM', 'url' => Surface::Crm->url(\App\Http\Admin\MoneyController::url($this->payment->invoice))];
    }
}

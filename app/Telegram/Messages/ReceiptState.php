<?php

namespace App\Telegram\Messages;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\PayMethod;
use App\Billing\Invoice;
use App\Billing\Receipts\Actions\Fiscalize;
use App\Billing\Receipts\Receipt;
use App\Garage\Car;
use App\Support\Money;
use App\Support\Surface;

/**
 * Чек 54-ФЗ — только владельцу (03.12.2026, владелец: «чеки для меня как кот в мешке, пусть Дмитрию Гурову Telegram пишет,
 * выставился чек или нет»): пробит (`done`), не пробился (`fail`), висит дольше получаса (`late`, `receipts:watch`).
 * Чек — документ кассы Эвотор (`Receipt`) или чек ЮKassa по попытке (`AcquiringPayment`). Кнопка — чек в ОФД, если касса
 * дала ссылку, иначе счёт в CRM.
 */
final class ReceiptState extends Message
{
    public function __construct(private Receipt|AcquiringPayment $of, private string $what) {}

    public function ownerOnly(): bool
    {
        return true;
    }

    public function offer(): ?\App\Offers\Offer
    {
        $i = $this->invoice();

        return $i ? ($i->deal?->offer ?? Car::ofInvoice($i)?->offer) : null;
    }

    private function attempt(): ?AcquiringPayment
    {
        return $this->of instanceof AcquiringPayment ? $this->of : $this->of->attempt;
    }

    private function invoice(): ?Invoice
    {
        $r = $this->of instanceof Receipt ? $this->of : null;

        return $r?->payment?->invoice ?? $this->attempt()?->link?->invoice;
    }

    private function refund(): bool
    {
        return $this->of instanceof Receipt && $this->of->operation === Receipt::REFUND;
    }

    protected function title(): string
    {
        $head = match ($this->what) {
            'done' => $this->refund() ? 'Чек возврата пробит' : 'Чек пробит',
            'late' => 'Чек не пробился за 30 минут',
            default => $this->refund() ? 'Чек возврата не пробился' : 'Чек не пробился',
        };
        $offer = $this->offer();

        return $head.($offer ? ' '.$offer->titleWithYear() : '');
    }

    protected function lines(): array
    {
        $r = $this->of instanceof Receipt ? $this->of : null;
        $attempt = $this->attempt();
        $i = $this->invoice();
        $sum = Money::rub($r?->amount ?? $attempt->amount).' '.($attempt ? PayMethod::label($attempt->method) : 'через СБП');
        $email = $r ? Fiscalize::email($r) : $attempt->link?->receiptEmail();

        return [
            $sum,
            $i ? $i->nounWithParty() : data_get($r?->payload, 'request.receipt.items.0.name'),
            $i?->manager() ? 'Менеджер '.$i->manager()->name : null,
            $email ? 'Чек на '.$email : null,
            $this->what !== 'done' && $r?->error ? $r->error : null,
            $this->what === 'late' && $r === null ? ($attempt?->provider === 'yookassa' && config('xcar.yookassa.receipt') ? 'ЮKassa ещё не пробила' : 'Документа кассы нет') : null,
        ];
    }

    protected function decisions(): array
    {
        return [];
    }

    protected function link(): array
    {
        if ($this->of instanceof Receipt && ($url = data_get($this->of->payload, 'ofd_receipt_url'))) {
            return ['text' => 'Чек в ОФД', 'url' => $url];
        }
        $i = $this->invoice();

        return $i
            ? ['text' => 'Счёт в CRM', 'url' => Surface::Crm->url(\App\Http\Admin\MoneyController::url($i))]
            : ['text' => 'Оплаты в CRM', 'url' => Surface::Crm->url('/work/money')];
    }
}

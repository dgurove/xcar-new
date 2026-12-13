<?php

namespace App\Notifications;

use App\Offers\Deal;

/**
 * Сделка дошла до оплаты, а счёта нет — ход наш (05.10.2026: без этого обе стороны ждали друг друга пять дней).
 * Сотрудникам в «Сделки»: ссылка ведёт прямо в «Выставить счёт».
 */
final class InvoiceNeededNotice extends Notice
{
    /** @param  ?string  $gap  `share` — гаражной не вписана наша доля (счёт со ссылкой встанет сам), `commission` — гаражной
     *  Совкомбанка не назначено вознаграждение (цену менеджер назвал), `ros_requisites` — у Р.О.С. нет реквизитов, иначе счёт
     *  руками (`Position::gapAction`) */
    public function __construct(private Deal $deal, private ?string $gap = null) {}

    /** С 13.12.2026 — тихо, строкой ленты: счёт — задача сотрудника (`App\Tasks\Sync`, вид «Счёт менеджеру»). */
    public function quiet(): bool
    {
        return true;
    }

    public function label(): string
    {
        return 'Нужен счёт';
    }

    public function title(): string
    {
        return \App\Workflow\Position::gapAction($this->gap, $this->deal)['title'].' '.$this->deal->offer->titleWithYear();
    }

    public function text(): ?string
    {
        $who = $this->deal->buyer ? 'Менеджер '.$this->deal->buyer->name : null;
        if ($this->gap !== 'send') {
            return $who;
        }
        $what = \App\Billing\PayOffer::unsent($this->deal)->map(fn ($i) => \App\Billing\PayOffer::line($i))->implode(', ');

        return implode(', ', array_filter([$what, $who ? mb_lcfirst($who) : null])) ?: null;
    }

    public function href(): string
    {
        return '/work/deals/'.$this->deal->id.'#money';
    }

    public function offerNumber(): ?int
    {
        return $this->deal->offer->number;
    }

    public function category(): string
    {
        return 'deals';
    }

    public function subject(): string
    {
        return '/work/deals/'.$this->deal->id;
    }
}

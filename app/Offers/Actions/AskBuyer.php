<?php

namespace App\Offers\Actions;

use App\Notifications\BuyerAskNotice;
use App\Offers\Deal;
use App\Users\User;
use App\Vendors\DealFormat;
use App\Workflow\Asks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Покупатель — дело менеджера сразу после «Беру в работу» (10.11.2026, владелец: «реквизиты требовать, как только взял в работу,
 * а не после того, как страховая запросила»; письмо страховой «пришлите реквизиты» — наша задача: отправить то, что он дал).
 * `ask` — после согласия: покупателя нет или он без данных — `buyer_asked_at` без срока (11.11.2026, владелец: «Альфа может попросить реквизиты
 * через месяц, зачем зазря торопить»), менеджеру
 * `BuyerAskNotice`. `settle` — после каждой правки покупателя и конца сделки: всё есть — дело гаснет.
 */
final class AskBuyer
{
    public function ask(Deal $deal, bool $notify = true, ?Carbon $now = null): bool
    {
        $deal->refresh();
        if ($deal->buyer_asked_at || ! $deal->buyer || $deal->buyerGap() === null) {
            return false;
        }
        $now ??= now();
        $deal->update(['buyer_asked_at' => $now]);
        if ($notify) {
            $id = $deal->id;
            DB::afterCommit(function () use ($id) {
                $deal = Deal::with(['buyer', 'offer'])->find($id);
                if ($deal?->buyer_asked_at && $deal->buyer) {
                    $deal->buyer->notify(new BuyerAskNotice($deal));
                }
            });
        }

        return true;
    }

    /**
     * Сверка (11.11.2026, владелец: у Макарова Volvo XC60 после «Беру в работу» — «Ждём поставщика», дела нет): отметку
     * ставил только живой переход «Беру в работу», а идущие и согласованные иначе (`AgreeDeal`, параллельные) оставались без
     * неё. Все согласованные, где покупатель нужен и его нет, получают дело молча — уведомление только у живого согласия.
     * Не на шаге «Нет реквизитов» (там покупатель — сама просьба шага), не на оплате и не на письме с реквизитами.
     *
     * @return Collection<int, Deal> те, кому дело поставили бы (`$apply = false`) или поставили
     */
    public function sweep(bool $apply = true): Collection
    {
        // Согласованные — и у вендора по комиссии (Совкомбанк) сразу: согласования у него нет (14.11.2026, `Deal::buyerOpen`).
        $deals = Deal::with(['buyer', 'offer.vendor', 'contract.buyer.party'])->active()
            ->where(fn ($q) => $q->whereNotNull('agreed_at')->orWhereHas('offer.vendor', fn ($v) => $v->where('deal_format', DealFormat::Commission->value)))
            ->whereNull('buyer_asked_at')->whereNotNull('buyer_id')->get()->filter(function (Deal $d) {
                $stage = $d->offer?->stage();

                return $stage && $stage->asks !== Asks::Buyer && ! $stage->isPayStep() && ! $stage->isRequisitesStep() && $d->buyerGap() !== null;
            })->values();
        if ($apply) {
            $deals->each(fn (Deal $d) => $this->ask($d, notify: false));
        }

        return $deals;
    }

    /**
     * «Запросить реквизиты» в шаге «Письмо с реквизитами» (18.11.2026, владелец: «пинает ещё раз менеджера в чате и в
     * уведомлениях»): сообщение в чат сделки — оно само уходит лентой, пушем и в Telegram (`Notify::chat`); чат закрыт —
     * `BuyerAskNotice`. Отметка `buyer_asked_at` — сейчас, в «Историю» — строка.
     */
    public function nudge(Deal $deal, User $by): void
    {
        $deal->loadMissing(['offer', 'buyer']);
        if (! $deal->buyer || ! $deal->offer) {
            return;
        }
        $deal->update(['buyer_asked_at' => now()]);
        // Отметка шага (11.12.2026, `Position::requisitesTodo`): запросили на этом шаге — «Ждём реквизиты», а не «Запросить» снова.
        if ($position = $deal->offer->unsetRelation('positions')->position(\App\Workflow\Track::Sale)) {
            $position->update(['payload' => [...($position->payload ?? []), 'buyer_asked' => now()->toIso8601String()]]);
        }
        $deal->offer->log(\App\Offers\OfferEventType::Note, $by, ['text' => 'Запросили реквизиты у менеджера']);
        // Счёт и договор наши (ПРАЙМ, Р.О.С., 26.11.2026: «Спросить менеджера» у Совкомбанка) — не «поставщик просит».
        // Без «вы» и без перечислений (10.12.2026, владелец: «достаточно писать … Нужно заполнить покупателя в сделке»).
        $text = $deal->schemeOf()->paysCar()
            ? 'Для счёта и договора нужно заполнить покупателя в сделке'
            : 'Поставщик просит реквизиты для счёта. Нужно заполнить покупателя в сделке';
        $id = $deal->id;
        DB::afterCommit(function () use ($id, $text) {
            $deal = Deal::with(['buyer', 'offer'])->find($id);
            if (! $deal?->buyer) {
                return;
            }
            if ($deal->offer->chatOpenFor($deal->buyer)) {
                app(\App\Chats\Actions\PlatformMessage::class)(app(\App\Chats\Actions\OpenChat::class)($deal->offer, $deal->buyer, greet: false), $text, ask: \App\Chats\Needs::BUYER);
            } else {
                $deal->buyer->notify(new BuyerAskNotice($deal));
            }
        });
    }

    public static function settle(Deal $deal): void
    {
        if ($deal->buyer_asked_at && (! $deal->isActive() || $deal->buyerGap() === null)) {
            $deal->forceFill(['buyer_asked_at' => null])->saveQuietly();
        }
    }
}

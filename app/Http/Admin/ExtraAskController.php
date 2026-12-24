<?php

namespace App\Http\Admin;

use App\Offers\Actions\SettleExtraAsk;
use App\Offers\ExtraAsk;
use App\Offers\Offer;
use App\Offers\TakeApproval;
use App\Offers\TakeApprovals;
use App\Workflow\Actions\TakeForManager;
use Illuminate\Http\Request;

/**
 * Доп. просьба в CRM (18.11.2026, `Offers\ExtraAsk`): «Вопрос не решён» — снова ждём поставщика, «Ответили не письмом», решение за
 * менеджера («Берёт» / «Отказался»). Дверь — работа со сделкой (`canEditDeals`).
 */
final class ExtraAskController
{
    public function reopen(Request $request, Offer $offer, ExtraAsk $ask, SettleExtraAsk $settle)
    {
        abort_unless($ask->offer_id === $offer->id, 404);
        $settle->reopen($ask, $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Снова ждём ответа поставщика');
    }

    public function phone(Request $request, Offer $offer, ExtraAsk $ask, SettleExtraAsk $settle)
    {
        abort_unless($ask->offer_id === $offer->id, 404);
        $settle->byPhone($ask, $request->user(), $request->string('phone_answer')->limit(2000, '')->value());

        return back(fallback: "/offers/{$offer->number}")->with('toast', $ask->fresh()->isOpen() ? 'Ждём решения менеджера' : 'Просьба решена');
    }

    /** «Не запрашивать…» на просьбе менеджера (27.11.2026, `Offers\ExtraWant`): снять, ему в чат — почему. */
    public function skip(Request $request, Offer $offer, ExtraAsk $ask, SettleExtraAsk $settle)
    {
        abort_unless($ask->offer_id === $offer->id, 404);
        $settle->skip($ask, $request->user(), $request->string('skip_text')->limit(1000, '')->value());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Доп. запрос снят, менеджеру написали в чат');
    }

    /** «Уже написали»: обычное письмо поставщику после просьбы менеджера и есть его доп. запрос. */
    public function credit(Request $request, Offer $offer, ExtraAsk $ask, SettleExtraAsk $settle)
    {
        abort_unless($ask->offer_id === $offer->id, 404);
        $settle->credit($ask, $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', $ask->fresh()->phase() === ExtraAsk::SUPPLIER ? 'Ждём ответа поставщика' : 'Поставщик уже ответил');
    }

    public function decide(Request $request, Offer $offer, SettleExtraAsk $settle, TakeForManager $take)
    {
        $data = $request->validate(['decision' => ['required', 'in:'.ExtraAsk::TAKE.','.ExtraAsk::DROP]]);
        $deal = $offer->deal()->first();
        abort_unless($deal?->isActive(), 404);
        // «Берёт» за менеджера сразу — админ (07.12.2026, `User::takesForManager`) и модератор у менеджера с `staff_takes`; остальным
        // модераторам — просьба согласовать (`Offers\TakeApprovals`). «Не берёт» — и модератор.
        if ($data['decision'] === ExtraAsk::TAKE && ! $request->user()->takesForManager($deal->buyer)) {
            TakeApprovals::ask($offer, TakeApproval::EXTRA, null, $request->user(), $request->string('approval_note')->value());

            return back(fallback: "/offers/{$offer->number}")->with('toast', 'Попросили '.TakeApprovals::whom().' согласовать');
        }
        $data['decision'] === ExtraAsk::TAKE ? $take->extra($deal, $request->user()) : $settle->decide($deal, $data['decision'], $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', $data['decision'] === ExtraAsk::TAKE ? 'Менеджер берёт, сделка идёт дальше' : 'Сделка отменена');
    }
}

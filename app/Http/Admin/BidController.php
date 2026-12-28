<?php

namespace App\Http\Admin;

use App\Offers\Actions\AnswerCounter;
use App\Offers\Actions\DeclineBid;
use App\Offers\Actions\MakeCounter;
use App\Offers\Actions\PlaceBidFor;
use App\Offers\Actions\RestoreBid;
use App\Offers\Actions\ReviseBid;
use App\Offers\Bid;
use App\Offers\BidKind;
use App\Offers\Offer;
use App\Support\Money;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BidController
{
    /**
     * «+ Подтверждение» (`PlaceBidFor`): за менеджера без интернета или «Себе» (08.12.2026, `whom=self` и менеджер не выбран) —
     * встаёт в список, принимают обычным «Принять». Вносят админ и модератор.
     */
    public function storeFor(Request $request, Offer $offer, PlaceBidFor $place)
    {
        $ours = $request->input('whom') === 'self' && blank($request->input('manager_id'));
        $data = $request->validate([
            'manager_id' => [$ours ? 'nullable' : 'required', 'integer', 'exists:users,id'],
            'kind' => ['nullable', Rule::enum(BidKind::class)],
            'amount' => ['nullable', 'string', 'max:20'],
            'comment' => ['nullable', 'string', 'max:300'],
        ], ['manager_id.required' => 'За кого: «Себе» или менеджер']);
        $by = $request->user();
        $manager = $ours ? $by : User::findOrFail($data['manager_id']);
        $amount = Money::rubles($data['amount'] ?? null) ?: null;
        $kind = BidKind::tryFrom($data['kind'] ?? '') ?? BidKind::Buyer;
        $place($offer, $manager, $by, $amount, $kind, trim((string) ($data['comment'] ?? '')) ?: null, $ours);

        return back()->with('toast', $ours ? ($kind === BidKind::Garage ? 'Себе в гараж внесено' : 'Подтверждение «Себе» внесено') : 'Подтверждение '.$manager->shortName().' внесено');
    }

    /**
     * «Изменить…» у подтверждения (22.11.2026; прежде «Поправить цену…» — опечатка в цене, 02.11.2026): цена и вид «Для
     * покупателя» ↔ «В гараж», `ReviseBid`. Без `kind` — вид прежний (старая форма «Поправить цену», `/amount`).
     */
    public function revise(Request $request, Bid $bid, ReviseBid $revise)
    {
        $kind = BidKind::tryFrom((string) $request->input('kind')) ?? $bid->kind;
        $data = $request->validate(['amount' => [$kind === BidKind::Buyer ? 'required' : 'nullable', 'string', 'max:20']], ['amount.required' => 'Нужна цена']);
        $bid = $revise($bid, $kind, Money::rubles($data['amount'] ?? null) ?: null, $request->user());

        return back()->with('toast', 'Подтверждение '.$bid->user->shortName().': '.($bid->kind === BidKind::Garage ? 'в гараж' : Money::rub((int) $bid->amount)));
    }

    public function decline(Request $request, Bid $bid, DeclineBid $decline)
    {
        $decline($bid, $request->user());

        return back()->with('toast', 'Подтверждение отклонено');
    }

    /** «Вернуть в резерв» у отклонённого (28.12.2026, `RestoreBid`). */
    public function restore(Request $request, Bid $bid, RestoreBid $restore)
    {
        $restore($bid, $request->user());

        return back()->with('toast', $bid->offer->deal()->exists() ? 'В резерве: '.$bid->user->shortName() : 'Подтверждение возвращено: '.$bid->user->shortName());
    }

    /** Контрпредложение к подтверждению (26.10.2026): своя цена выше цены менеджера, комментарий по желанию. */
    public function counter(Request $request, Bid $bid, MakeCounter $make)
    {
        $data = $request->validate([
            'counter_amount' => ['required', 'string', 'max:20'],
            'counter_comment' => ['nullable', 'string', 'max:500'],
        ], ['counter_amount.required' => 'Нужна цена']);
        $make($bid, $request->user(), Money::rubles($data['counter_amount']), trim((string) ($data['counter_comment'] ?? '')) ?: null);

        return back()->with('toast', 'Контрпредложение отправлено '.$bid->user->shortName());
    }

    /**
     * Ответ на контрпредложение за менеджера (28.10.2026): он сказал устно — «Согласен» или «Отказался». Согласен — сразу шторка
     * «Принять» этого подтверждения (24.12.2026): в сделку его берёт человек, тут же и письмо поставщику.
     */
    public function answerCounter(Request $request, Bid $bid, AnswerCounter $answer)
    {
        $agree = $request->boolean('agree');
        $answer($bid, $bid->user, $agree, $request->user());

        $deal = $agree && $bid->offer->deal()->exists();

        return back()->with('open_sheet', $agree && ! $deal ? 'give-bid-'.$bid->id : null)
            ->with('toast', match (true) {
                ! $agree => 'За менеджера: отказался',
                $deal => 'За менеджера: согласен, ТС в сделке',
                default => 'За менеджера: согласен, осталось принять',
            });
    }

    public function withdrawCounter(Request $request, Bid $bid, MakeCounter $make)
    {
        $make->withdraw($bid->offer, $bid, $request->user());

        return back()->with('toast', 'Контрпредложение отозвано');
    }
}

<?php

namespace App\Http\Admin;

use App\Offers\Actions\MarkInterest;
use App\Offers\Actions\RegisterInterest;
use App\Offers\Interest;
use App\Offers\InterestState;
use App\Offers\Offer;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InterestController
{
    public function update(Request $request, Interest $interest, MarkInterest $mark)
    {
        $state = InterestState::from($request->validate(['state' => ['required', Rule::enum(InterestState::class)]])['state']);
        $mark($interest, $state, $request->user());

        return back()->with('toast', $state->label());
    }

    /**
     * Интерес за менеджера или на себя (13.10.2026, владелец): менеджер сказал устно — встаёт в тот же список с «внёс …»,
     * как подтверждение «+ За менеджера».
     */
    public function store(Request $request, Offer $offer, RegisterInterest $register)
    {
        // «Чей интерес» (05.12.2026): `who` — `me` или id менеджера либо покупателя с доступом; прежняя форма — `who=manager` и `manager_id`.
        $data = $request->validate([
            'who' => ['required', 'string', 'max:20'],
            'manager_id' => ['nullable', 'integer'],
            'comment' => ['nullable', 'string', 'max:300'],
        ]);
        $who = $data['who'] === 'manager' ? (string) ($data['manager_id'] ?? '') : $data['who'];
        $me = $who === 'me' || $who === (string) $request->user()->id;
        $user = $me ? $request->user() : (ctype_digit($who) ? User::find((int) $who) : null);
        if (! $me && ! ($user && ($user->isManager() || ($user->isBuyer() && $user->hasBuyerAccess())))) {
            throw ValidationException::withMessages(['who' => 'Интерес можно отметить за менеджера или покупателя']);
        }
        $register($offer, $user, trim((string) ($data['comment'] ?? '')) ?: null, $me ? null : $request->user());

        return back()->with('toast', $me ? 'Интерес отмечен' : 'Интерес отмечен: '.$user->shortName());
    }
}

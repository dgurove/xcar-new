<?php

namespace App\Http\Admin;

use App\Offers\Actions\TalkPrice;
use App\Offers\Deal;
use App\Offers\PriceTalk;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Новая цена сделки (28.12.2026, `PriceTalk`): открыть, ответить своей, оставить прежнюю — только админ, из CRM и XCAR Chat. */
class PriceTalkController
{
    public function store(Request $request, Deal $deal, TalkPrice $talks)
    {
        $by = $request->user();
        abort_unless($by->canManageCrm(), 403);
        $request->merge(['price' => blank($request->input('price')) ? null : Money::rubles($request->input('price'))]);
        $data = $request->validate(['do' => ['required', Rule::in(['open', 'counter', 'keep'])], 'price' => ['nullable', 'integer', 'min:1', 'required_if:do,counter']],
            ['price.required_if' => 'Нужна цена']);
        if ($data['do'] === 'open') {
            $talks->open($deal, $by, isset($data['price']) ? (int) $data['price'] : null);

            return back()->with('toast', isset($data['price']) ? 'Цена у менеджера' : 'Вопрос у менеджера');
        }
        $talk = PriceTalk::seen($deal, $request, price: $data['do'] === 'counter');
        if ($data['do'] === 'counter') {
            $talks->counter($talk, $by, (int) $data['price']);

            return back()->with('toast', 'Цена у менеджера');
        }
        $talks->keep($talk, $by);

        return back()->with('toast', 'Цена остаётся '.Money::rub($talk->amount_was));
    }
}

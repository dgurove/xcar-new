<?php

namespace App\Http\Cabinet;

use App\Offers\Actions\TalkPrice;
use App\Offers\Deal;
use App\Offers\PriceTalk;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Ответ менеджера сделки на новую цену (28.12.2026, `PriceTalk`): назвать свою или согласиться — из чата сайта и XCAR Chat. */
class PriceTalkController
{
    public function store(Request $request, Deal $deal, TalkPrice $talks)
    {
        $by = $request->user();
        abort_unless($deal->buyer_id === $by->id, 404);
        $request->merge(['price' => blank($request->input('price')) ? null : Money::rubles($request->input('price'))]);
        $data = $request->validate(['do' => ['required', Rule::in(['agree', 'price'])], 'price' => ['nullable', 'integer', 'min:1', 'required_if:do,price']],
            ['price.required_if' => 'Нужна цена']);
        $talk = PriceTalk::seen($deal, $request);
        $data['do'] === 'agree' ? $talks->agree($talk, $by) : $talks->propose($talk, $by, (int) $data['price']);

        return back();
    }
}

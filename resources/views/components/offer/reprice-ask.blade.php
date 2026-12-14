{{-- Новая закупочная — вопрос менеджеру (28.10.2026, `RepriceAsk`; с 03.11.2026 в любую сторону, только когда админ выбрал
     «Спросить», ни слова письма), первым в задаче сделки, гаража и над «Ваше подтверждение». Только его вопрос.
     С 10.11.2026 (владелец по 0790/046/09068/26: «где ввод его новой цены подтверждения») ответ — его цена: было → стало
     двумя парами (то, что он видит, `RepriceAsk::shownAs`, и цена продажи), его прежняя цена и поле новой; «Отказываюсь» —
     сделка отменяется / подтверждение снимается, с переспросом. Назвал по сделке — ждёт нашего решения; наше
     контрпредложение — «Согласен» / «Не согласен» (его цена остаётся в силе). --}}
@props(['deal' => null, 'bid' => null])
@php
    use App\Support\{Ago, Money};
    $me = auth()->user();
    $ask = $me ? \App\Offers\RepriceAsk::open()->where('user_id', $me->id)
        ->when($deal, fn ($q) => $q->where('deal_id', $deal->id), fn ($q) => $q->where('bid_id', $bid?->id ?? 0))
        ->with(['deal', 'bid'])->latest('id')->first() : null;
    $ask = $ask?->alive() ? $ask : null;
    $action = $ask ? '/reprice-asks/'.$ask->id : null;
@endphp
@if ($ask?->isCountered())
    <x-offer.answer-card {{ $attributes }} caption="Контрпредложение" :sum="$ask->counter_price"
        :sub="'ваша цена '.Money::rub((int) $ask->offered_price)" :due="$ask->due_at" :action="$action"
        agree-do="agree" decline-do="refuse" decline="Не согласен" :agree-ask="'Согласиться на '.Money::rub((int) $ask->counter_price).'?'"
        agree-text="Счёт и договор обновятся" decline-ask="Не соглашаться?" :decline-text="'В силе ваша цена '.Money::rub((int) $ask->offered_price)" error="reprice"/>
@elseif ($ask?->isOffered())
    <div {{ $attributes->class('counter-card') }}>
        <div class="text-sm text-accent-text">Новая цена отправлена</div>
        <div class="nums mt-1 text-[32px] font-semibold leading-tight">{{ Money::rub((int) $ask->offered_price) }}</div>
        <p class="mt-2 text-sm text-ink-muted">Ждём решения</p>
    </div>
@elseif ($ask?->agreesOnly())
    {{-- Гаражная (17.11.2026, владелец: «он не вводил цену подтверждения — спрашиваем, согласен ли он на новую цену закупки»): только
         закупочная было → стало и «Согласен» / «Отказываюсь»; цены продажи и поля цены нет. --}}
    <div {{ $attributes->class('counter-card') }}>
        <div class="text-sm text-accent-text">Закупочная изменилась</div>
        <div class="mt-2 flex flex-col gap-1">
            <div class="flex items-baseline justify-between gap-3"><span class="text-ink-muted">Было</span><span class="nums">{{ Money::rub($ask->from_price) }}</span></div>
            <div class="flex items-baseline justify-between gap-3"><span class="text-ink-muted">Стало</span><span class="nums font-semibold">{{ Money::rub($ask->to_price) }}</span></div>
        </div>
        @error('reprice')<p class="mt-2 text-sm text-danger">{{ $message }}</p>@enderror
        <form method="post" action="{{ $action }}" class="mt-4" data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-text="Закупочная ТС в гараже станет {{ Money::rub($ask->to_price) }}" data-turbo-confirm-label="Да, согласен" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}">
            @csrf<input type="hidden" name="do" value="agree_cost">
            <button type="submit" class="btn btn-accent w-full">Согласен на {{ Money::rub($ask->to_price) }}</button>
        </form>
        <form method="post" action="{{ $action }}" class="mt-2" data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-text="{{ $ask->declineMeans() }}" data-turbo-confirm-label="Да, отказываюсь" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}">
            @csrf<input type="hidden" name="do" value="decline">
            <button type="submit" class="btn btn-quiet w-full" data-turbo-confirm-danger>Отказываюсь</button>
        </form>
        <p class="mt-2 text-sm">Ответ нужен до <span class="nums">{{ Ago::html($ask->due_at->setTimezone('Europe/Moscow'), true, words: false) }}</span></p>
    </div>
@elseif ($ask)
    @php $p = $ask->pairs(); $was = $ask->amountWas(); $low = $errors->has('low'); @endphp
    <div {{ $attributes->class('counter-card') }}>
        <div class="text-sm text-accent-text">Цена изменилась</div>
        <div class="mt-2 flex flex-col gap-1">
            <div class="flex items-baseline justify-between gap-3"><span class="text-ink-muted">Было</span><span class="nums">{{ $p['was'] }}</span></div>
            <div class="flex items-baseline justify-between gap-3"><span class="text-ink-muted">Стало</span><span class="nums font-semibold">{{ $p['now'] }}</span></div>
        </div>
        @if ($was)<p class="nums mt-2 text-sm text-ink-muted">Ваша цена подтверждения {{ Money::rub($was) }}</p>@endif
        <form method="post" action="{{ $action }}" class="mt-4 flex flex-col gap-2">
            @csrf<input type="hidden" name="do" value="price"><input type="hidden" name="low_ok" value="{{ $low ? '1' : '' }}">
            <x-ui.field name="price" label="Новая цена подтверждения, ₽" :id="'reprice-price-'.$ask->id" :value="old('price')" required/>
            @foreach (['amount', 'reprice', 'reprice_price'] as $key)@error($key)<p class="text-sm text-danger">{{ $message }}</p>@enderror @endforeach
            {{-- «Вы уверены?» и у обычной цены (19.11.2026, `Warnings`); после ответа «ниже порога» кнопка сама «Да, отправить» — без второго окна. --}}
            <button type="submit" class="btn btn-accent w-full" @unless ($low) data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-label="Да, отправить" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}" @endunless>{{ $low ? 'Да, отправить' : 'Отправить цену' }}</button>
        </form>
        <form method="post" action="{{ $action }}" class="mt-2" data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-text="{{ $ask->declineMeans() }}" data-turbo-confirm-label="Да, отказываюсь" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}">
            @csrf<input type="hidden" name="do" value="decline">
            <button type="submit" class="btn btn-quiet w-full" data-turbo-confirm-danger>Отказываюсь</button>
        </form>
        <p class="mt-2 text-sm">Ответ нужен до <span class="nums">{{ Ago::html($ask->due_at->setTimezone('Europe/Moscow'), true, words: false) }}</span></p>
    </div>
@endif

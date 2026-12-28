{{-- Под последним сообщением о новой цене сделки (28.12.2026, `Offers\PriceTalk`, `chat_messages.ask = price`; вид — макет
     `notes/mockups/price-talk-2026-12-28.html`). Менеджеру: «Назвать цену» или «Согласен» и «Контрпредложение…». Админу, когда ход наш:
     «Принять…» (сразу деньги сделки; ниже закупочной кнопки нет), «Контрпредложение…», «Оставить … ₽»; согласился — «Вознаграждение и
     подбор…». Остальным — чей ход. Сообщение последнее и цена живая — проверил вызывающий (`chat/message`). --}}
@props(['talk', 'chat', 'user' => null, 'readonly' => false])
@php
    use App\Offers\PriceTalk;
    use App\Support\Money;
    $deal = $talk->deal;
    $manager = ! $readonly && $user && $user->id === $talk->user_id;
    $admin = ! $readonly && ! $manager && $user?->canManageCrm() && \App\Chats\Chat::staffView($user);
    $id = 'price-'.$talk->id.'-'.$talk->state.'-chat';
@endphp
<div class="contents">
    <div class="msg-step">
        @if ($manager && $talk->state === PriceTalk::ASKED)
            <button type="button" class="btn btn-accent btn-block" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}-name:open">Назвать цену</button>
        @elseif ($manager && $talk->state === PriceTalk::OFFERED)
            <div class="msg-step-keys">
                <form method="post" action="/deals/{{ $deal->id }}/price-talk" data-turbo-frame="_top">
                    @csrf
                    <input type="hidden" name="do" value="agree"><input type="hidden" name="talk" value="{{ $talk->id }}"><input type="hidden" name="seen" value="{{ $talk->price }}">
                    <button class="btn btn-accent btn-block">Согласен</button>
                </form>
                <button type="button" class="btn btn-quiet btn-block" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}-name:open">Контрпредложение…</button>
            </div>
        @elseif ($manager)
            <div class="msg-step-off"><span>Ждём ответа XCAR</span></div>
        @elseif ($admin && $talk->state === PriceTalk::AGREED)
            <button type="button" class="btn btn-accent btn-block" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}-final:open">Вознаграждение и подбор…</button>
        @elseif ($admin && $talk->state === PriceTalk::PROPOSED)
            <div class="msg-step-keys">
                @if ($talk->acceptable())<button type="button" class="btn btn-accent btn-block" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}-final:open">Принять…</button>@endif
                <button type="button" class="btn btn-quiet btn-block" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}-own:open">Контрпредложение…</button>
                <x-deal.price-talk-keep :deal="$deal" :talk="$talk"><button class="btn btn-quiet btn-block">{{ $talk->keepWord() }}</button></x-deal.price-talk-keep>
            </div>
        @else
            <div class="msg-step-off"><span>{{ $talk->hisTurn() ? 'Ждём ответа менеджера' : 'Ждём ответа XCAR' }}</span></div>
        @endif
    </div>
    {{-- Шторки — рядом с кнопками, а не в них: правила `.msg-step .btn` чужие. Приезжают вместе с пузырём, всегда по этой цене. --}}
    @if ($manager && $talk->hisTurn())
        <x-deal.price-name-sheet :deal="$deal" :talk="$talk" :id="$id.'-name'"/>
    @elseif ($admin && ! $talk->hisTurn())
        @if ($talk->acceptable())<x-deal.price-final-sheet :deal="$deal" :talk="$talk" :id="$id.'-final'"/>@endif
        @if ($talk->state === PriceTalk::PROPOSED)<x-deal.price-talk-sheet :deal="$deal" :talk="$talk" :id="$id.'-own'"/>@endif
    @endif
</div>

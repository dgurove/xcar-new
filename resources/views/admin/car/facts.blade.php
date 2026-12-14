{{-- Сведения шапки окна и страницы машины — строками со значком (12.11.2026, владелец про фразу «Санкт-Петербург, 78, у
     владельца, Владислав Митрофанов, без оплаты, счёт ПРАЙМ при продаже, 8 дней на этапе»: «неадекватно»): где машина, кто
     её держит (`CarView::holder`) и на каких условиях, приём и галерея, публикация для других. Каждое — один раз: ниже в окне
     не повторяется (шаг пути говорит «Менеджер», срок шага — в шаге). Вид — `x-ui.info`, правило «сведения значками»;
     менеджер сделки — плашкой чата над ними (22.11.2026). --}}
@php
    $holder = $car->holder();
    $left = $gallery || ! $admin || ! $offer->state->acceptsBids() ? null : $offer->secondsLeft();
    // Держатель — менеджер сделки или гаража (22.11.2026, владелец: «просто такой же блок переписки с менеджером, как на странице
    // сделки»): плашкой чата `x-deal.chat-card` — аватар, имя, последнее сообщение, непрочитанные; нажатие — чат, переписки нет —
    // заводит. Без роли («гараж, без оплаты…» — ниже в «Продаже»), телефона, «Что показываем» и ссылки (они — на странице и в шагах).
    $chatDeal = $car->holderDeal();
@endphp
@if ($chatDeal)<x-deal.chat-card :deal="$chatDeal" :chat="$chatDeal->is($car->deal) ? $car->dealChat() : false" class="w-full"/>@endif
@php ob_start(); @endphp
{{-- Где машина — текстом у кодов в шапке окна (12.11.2026), здесь не повторяется. --}}
@if ($holder && ! $chatDeal)
    <div class="info-row flex-wrap">
        @if ($holder['user'])<x-ui.avatar :user="$holder['user']" :size="20" class="mt-px shrink-0"/>@else<x-ui.icon name="person" class="info-icon size-5"/>@endif
        {{-- Гаражную «платим мы» передают другому нажатием на плашку (19.11.2026, `HandOverGarage`), как пунктом «⋯» «Передать…». --}}
        @if ($handGarage ?? false)
            <button type="button" class="min-w-0 flex-1 text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="garage-holder-{{ $offer->number }}:open">
                <span class="flex items-center gap-1"><span class="min-w-0 break-words">{{ $holder['name'] }}</span><x-ui.chevron class="shrink-0"/></span>
                <span class="info-sub">{{ $holder['role'] }}</span>
            </button>
        @else
            <span class="min-w-0 flex-1">
                <span class="block break-words">{{ $holder['name'] }}</span>
                <span class="info-sub">{{ $holder['role'] }}</span>
            </span>
        @endif
        @if ($holder['user']?->phone)<x-ui.phone :user="$holder['user']" class="shrink-0"/>@endif
    </div>
@endif
@if (! $intake && $left !== null && $left > 0)
    <x-ui.info-row icon="wait"><span class="nums {{ $offer->isEndingSoon() ? 'text-urgent' : '' }}">приём <span data-controller="timer" data-timer-until-value="{{ $offer->bids_close_at->toIso8601String() }}" data-timer-done-value="закрыт" data-timer-coarse-value="true">{{ \App\Support\Ago::left($offer->bids_close_at, 'ещё') }}</span></span></x-ui.info-row>
@elseif (! $intake && ! $gallery && $car->selling() && $offer->closed() && $admin && ! $offer->refused_at)
    <x-ui.info-row icon="wait"><span class="text-ink-muted">приём закрыт</span></x-ui.info-row>
@endif
{{-- Окно галереи (08.10.2026): висит — карточкой «Галерея» с «+ Интерес» верхом окна и страницы (05.12.2026, владелец: «галерея
     два раза написана», «Интерес» был внизу), здесь не повторяется; кончилось, а машина продаётся — до какого числа висело. --}}
@if (! $gallery && $offer->gallery_from && $car->selling())
    <x-ui.info-row icon="view-grid"><span class="nums text-ink-muted">в галерее до {{ \App\Support\Ago::html($offer->gallery_until, true, words: false) }}</span></x-ui.info-row>
@endif
{{-- Опубликована для других менеджеров поверх сделки (`PublishDeal`, 12.11.2026): нажатие — шторка публикации (кому, срок, снять). --}}
@if ($offer->showsDealAsOpen())
    {{-- Шторка публикации — у админа (10.12.2026: модератору строка нажималась впустую); ему — та же строка без кнопки. --}}
    @if (auth()->user()?->canManageCrm())
        <x-ui.info-row icon="label"><button type="button" class="nums text-left text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="deal-publish:open"><x-offer.published-for :offer="$offer"/></button></x-ui.info-row>
    @else
        <x-ui.info-row icon="label"><span class="nums text-accent-text"><x-offer.published-for :offer="$offer"/></span></x-ui.info-row>
    @endif
@endif
@php $rows = trim(ob_get_clean()); @endphp
@if ($rows !== '')<x-ui.info :class="$class ?? 'w-full'">{!! $rows !!}</x-ui.info>@endif

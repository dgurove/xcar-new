{{-- Оценки менеджеров под полем цены продажи (11.10.2026) — группой строк, как в «Настройках» iOS. Строка и есть кнопка:
     оценил — справа сумма, нажатие — лист «Взять ценой продажи N ₽?» с «Взять» / «Отклонить» (`estimate_pick_controller`);
     думает — срок под именем, нажатие — «Снять с оценки?». Последняя строка — «Отдать ещё»; первый раз отдают из «Действий» карточки.
     correction — «Оцененные»: цена уже стоит, менеджеры её корректируют. «Согласен» — зелёным словом, решать нечего;
     своя цена — с разницей к цене админа; «Оставить N ₽» закрывает просьбы с ценой админа.
     Отказ (11.10.2026) — строкой «отказался», справа «хочет N»; когда и почему — шторкой по нажатию. --}}
@php
    $n = $offer->number;
    // Модератор с галкой продажи оценку только берёт; спросить, снять и отклонить — админ (29.12.2026).
    $asks = auth()->user()->canManageCrm();
    $correction ??= false;
    $price = (int) $offer->asking_price;
    $proposals = $asks && $correction && $offer->openEstimates->contains->proposes();
@endphp
<div @class(['mt-4' => ! $correction])>
    {{-- Корректировка — о какой цене ответы: строкой сверху; у оценки над группой поле цены, ей хватает подписи. --}}
    @if ($correction)<p class="mb-2 flex items-baseline justify-between gap-3"><span class="text-sm text-ink-muted">Цена продажи</span><span class="nums font-semibold">{{ \App\Support\Money::rub($price) }}</span></p>
    @elseif ($offer->openEstimates->isNotEmpty() || $offer->declinedEstimates->isNotEmpty())<p class="list-cap">Оценки менеджеров</p>@endif
    <div class="list">
        @foreach ($offer->openEstimates as $e)
            @if ($e->agreed())
                <div class="row">
                    <x-ui.avatar :user="$e->user" :size="32"/>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate">{{ $e->user->shortName() }}</span>
                        <span class="row-sub">{{ $e->givenAgo() }}{{ $e->showsDeclared() ? '' : ', без заявленной' }}</span>
                    </span>
                    <x-ui.state tone="open" class="shrink-0">согласен</x-ui.state>
                </div>
            @elseif ($e->isGiven())
                <div class="contents" data-controller="estimate-pick" data-estimate-pick-title-value="{{ $e->exclusive_days && ! $correction ? 'Взять '.\App\Support\Money::rub($e->amount).' и выставить только ему на '.\App\Offers\Estimate::daysWord($e->exclusive_days).'?' : 'Взять ценой продажи '.\App\Support\Money::rub($e->amount).'?' }}">
                    <button type="button" class="row w-full text-left" data-action="estimate-pick#open">
                        <x-ui.avatar :user="$e->user" :size="32"/>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate">{{ $e->user->shortName() }}</span>
                            <span class="row-sub">{{ $e->givenAgo() }}{{ $e->showsDeclared() ? '' : ', без заявленной' }}</span>
                        </span>
                        <span class="flex shrink-0 flex-col items-end">
                            <span class="nums font-semibold">{{ \App\Support\Money::rub($e->amount) }}</span>
                            @if ($correction && $price)<span class="nums text-sm text-ink-muted">{{ $e->amount > $price ? '+' : '−' }}{{ \App\Support\Money::nums(abs($e->amount - $price)) }}</span>@endif
                        </span>
                        <x-ui.chevron/>
                    </button>
                    <form method="post" action="/offers/{{ $n }}/estimates/{{ $e->id }}/take" data-estimate-pick-target="take" data-price-guard="edit" data-price-guard-offer="{{ $n }}" data-price-guard-asking="{{ $e->amount }}" data-turbo-confirm-text="{{ $e->user->shortName() }}, {{ $e->givenAgo() }}{{ $correction && $price ? ', ваша цена '.\App\Support\Money::rub($price) : '' }}" hidden>@csrf</form>
                    @if ($asks)<form method="post" action="/offers/{{ $n }}/estimates/{{ $e->id }}/reject" data-estimate-pick-target="reject" hidden>@csrf</form>@endif
                </div>
            @else
                {{-- Обещан эксклюзив за оценку (`Exclusive`) — снять только с тем же предупреждением, что «Выставить всем…». --}}
                @php $promised = $e->exclusive_days > 0 && ! $e->withdrawn_at && ! $e->exclusive_until; @endphp
                <form method="post" action="/offers/{{ $n }}/estimates/{{ $e->id }}" class="contents" data-turbo-confirm="Снять {{ $e->user->shortName() }} с оценки?" data-turbo-confirm-label="Снять"
                      @if ($promised) data-turbo-confirm-text="Обещано {{ \App\Offers\Estimate::daysWord($e->exclusive_days) }} только ему в продаже. Если снять, машину можно будет выставить всем" @endif>
                    @csrf @method('delete')@if ($promised)<input type="hidden" name="waive" value="1">@endif
                    <button type="submit" class="row w-full text-left" @disabled(! $asks)>
                        <x-ui.avatar :user="$e->user" :size="32"/>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate">{{ $e->user->shortName() }}</span>
                            {{-- Одна мысль под именем: что делает и сколько осталось; прежняя сумма отклонённого — справа зачёркнутой. --}}
                            {{-- Одним куском: части `.list .row-sub` разводятся отступом, и «, без заявленной» отъезжало от срока. --}}
                            <span class="row-sub"><span>@if ($e->isOverdue())<x-offer.estimate-left :estimate="$e"/>@else{{ $correction ? 'проверяет' : 'оценивает' }}{{ $e->rejected_at ? ' заново' : '' }}, <x-offer.estimate-left :estimate="$e" class="!text-current"/>@endif{{ $e->showsDeclared() ? '' : ', без заявленной' }}{{ $e->exclusive_days ? ', потом только ему '.\App\Offers\Estimate::daysWord($e->exclusive_days) : '' }}</span></span>
                        </span>
                        @if ($e->rejected_at && $e->rejected_amount)<span class="nums shrink-0 text-sm text-ink-muted line-through">{{ \App\Support\Money::nums($e->rejected_amount) }}</span>@endif
                    </button>
                </form>
            @endif
        @endforeach
        @foreach ($offer->declinedEstimates as $e)
            @php
                // С чем сравнить желаемую: цена XCAR у корректировки, иначе заявленная.
                $mark = $e->isCorrection() ? $e->base_price : $offer->declaredPrice();
                $delta = $mark ? $e->wish_price - $mark : 0;
            @endphp
            <div class="contents" data-controller="sheet">
                <x-ui.sheet-row>
                    <x-ui.avatar :user="$e->user" :size="32"/>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate">{{ $e->user->shortName() }}</span>
                        <span class="row-sub"><span><span class="text-danger">отказался</span> {{ $e->declinedWhen() }}{{ $e->showsDeclared() ? '' : ', без заявленной' }}</span></span>
                    </span>
                    <span class="flex shrink-0 flex-col items-end">
                        <span class="nums">{{ \App\Support\Money::rub($e->wish_price) }}</span>
                        <span class="text-sm text-ink-muted">хочет</span>
                    </span>
                    <x-ui.chevron/>
                </x-ui.sheet-row>
                <x-ui.sheet id="estimate-declined-{{ $e->id }}" title="Отказ от оценки">
                    <div class="money-hero">
                        <span class="mb-2 block"><x-ui.avatar :user="$e->user" :size="64"/></span>
                        <span class="text-base">{{ $e->user->shortName() }}</span>
                        <span class="money-hero-state !mt-0.5"><span class="text-danger">отказался {{ $e->declinedWhen() }}</span>@unless ($e->showsDeclared())<span class="text-ink-muted">, без заявленной</span>@endunless</span>
                        <span class="money-hero-cap mt-4">Хочет</span>
                        <span class="money-hero-sum nums">{{ \App\Support\Money::nums($e->wish_price) }} <small>₽</small></span>
                        {{-- Ориентир и разница — той же строкой, что у менеджера в листе отказа. --}}
                        @if ($mark)<span class="money-hero-car mt-2 nums">{{ $e->isCorrection() ? 'цена XCAR' : 'заявленная' }} {{ \App\Support\Money::rub($mark) }}@if ($delta)<span class="estimate-diff">{{ $delta > 0 ? '+' : '−' }}{{ \App\Support\Money::nums(abs($delta)) }}</span>@endif</span>@endif
                    </div>
                    @if ($e->decline_reason)
                        <p class="estimate-reason">{{ $e->decline_reason }}</p>
                    @endif
                    @if ($asks)
                    <form method="post" action="/offers/{{ $n }}/estimates/{{ $e->id }}/again" class="sheet-foot mt-5">
                        @csrf
                        <button type="submit" class="btn btn-accent w-full">Спросить снова</button>
                    </form>
                    @endif
                </x-ui.sheet>
            </div>
        @endforeach
        @if ($proposals)
            <form method="post" action="/offers/{{ $n }}/estimates/keep" class="contents" data-turbo-confirm="Оставить цену {{ \App\Support\Money::rub($price) }}?" data-turbo-confirm-text="Корректировки менеджеров закроются" data-turbo-confirm-label="Оставить">
                @csrf
                <button type="submit" class="row w-full text-left"><x-ui.row-icon name="done" size="s"/><span class="min-w-0 flex-1">Оставить <span class="nums">{{ \App\Support\Money::rub($price) }}</span></span></button>
            </form>
        @endif
        {{-- Шторка одна с пунктом «⋯» — среди шторок машины (`admin.car.sheets`): здесь она второй раз не рисуется. --}}
        @if ($managers->isNotEmpty())
            <button type="button" class="row w-full text-left text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="estimate-ask-{{ $n }}:open"><x-ui.row-icon name="add" tone="accent" size="s"/><span class="min-w-0 flex-1">{{ $correction ? 'Спросить ещё' : 'Отдать ещё' }}</span></button>
        @endif
    </div>
</div>

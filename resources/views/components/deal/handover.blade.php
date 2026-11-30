{{-- Получение автомобиля в CRM (04.10.2026): кто забирает ТС у владельца и с кем говорить — те же факты, что менеджер
     видит на своей странице сделки (`Offers\Handover`). Владелец, телефон и адрес — поля предложения: письмо вендора
     заполняет их само (`TakeContactFromLetter`), здесь их правят (их же читает вывоз в логистике). Кто забирает — та же шторка
     «Кто вывозит» дорожки «Вывоз».
     compact — карточка строки (раздел), иначе — карточка страницы сделки; lane — внутри дорожки «Вывоз» редактора
     (06.10.2026): без своего заголовка и «Кто забирает» — это «⋯» самой дорожки.
     Контакт — текстом, «Изменить / Готово» ставит на его место поля (07.10.2026, владелец: «слишком много полей, человек
     путается»; `edit_card_controller`, как ТС и цены редактора). Пусто — «Добавить», ошибка — сразу поля. --}}
@props(['deal', 'compact' => false, 'lane' => false])
@php
    $offer = $deal->offer;
    $handover = \App\Offers\Handover::for($deal, staff: true);
    $sheet = $offer->pickup()?->isOpen() && ! $offer->pickedUp();
    $keys = ['insured_name', 'insured_phone', 'insured_phone2', 'inspection_address'];
    $empty = ! $offer->insured_name && ! $offer->insured_phone && ! $offer->inspection_address;
    // Ни владельца, ни телефона — «Добавить», даже если адрес есть (15.11.2026: «Контакт владельца — Изменить» над одним адресом).
    $noContact = ! $offer->insured_name && ! $offer->insured_phone;
    // Несколько контактов владельца (17.11.2026) — списком; один (и его второй телефон) — как было. Правка — всеми.
    $contacts = \App\Cars\OwnerContacts::of($offer);
    $listed = \App\Cars\OwnerContacts::listed($offer);
    $form = 'handover-'.$deal->id;
    // Адрес — то же поле, что в «Транспортном средстве» редактора: открываться только на ошибку своей формы (`_form`).
    $editing = old('_form') === $form && $errors->hasAny($keys);
@endphp
@if ($deal->isActive() && ! $deal->isGarage())
    {{-- Машина на нашей парковке — правки контакта нет (ни «Изменить», ни полей): и контроллера правки нет, иначе он падает без целей. --}}
    <section {{ $attributes->class([$compact ? '' : 'box']) }} @unless ($handover->park) data-controller="edit-card" data-edit-card-form-value="{{ $form }}" @if ($editing) data-edit-card-editing-value="true" @endif @endunless>
        {{-- Кнопки уходят строкой ниже, когда заголовку с местом тесно (06.11.2026: в окошке сделки он сжимался в три строки). --}}
        <div class="flex flex-wrap items-start gap-x-3 gap-y-2">
            <div class="flex min-w-[min(100%,14rem)] flex-1 flex-wrap items-center gap-x-3 gap-y-1.5">
            {{-- В дорожке «Вывоз» своего заголовка нет — подписью, чей контакт: иначе «Добавить» висело одно (03.11.2026). --}}
            @if ($lane)<span class="text-sm text-ink-muted">Контакт владельца</span>@else<h2 class="{{ $compact ? 'detail-section !mb-0' : 'box-title' }}">Получение автомобиля</h2>@endif
            {{-- В дорожке «Вывоз» кто забирает и где — её собственные строки и лесенка: здесь бы это шло вторым и третьим разом
                 (28.10.2026, «Едет на парковку / забирает менеджер / Едет на нашу парковку / Забирает сам»). --}}
            @if ($handover->where && ! ($lane && ($handover->park || $offer->pickup())))<x-ui.place class="text-sm">{{ $handover->where === 'У вас' ? 'У менеджера' : $handover->where }}</x-ui.place>@endif
            @if ($lane)
            @elseif ($deal->viaSupplier() && ! $deal->buyer_id)
                <x-ui.state tone="open">забирает покупатель</x-ui.state>
            @elseif ($handover->buyerPicks)
                <x-ui.state :tone="$handover->open ? 'open' : 'muted'">{{ $handover->open ? 'забирает менеджер, ему видно' : 'забирает менеджер' }}</x-ui.state>
            @elseif ($offer->pickup())
                <x-ui.state tone="muted">{{ $offer->pickup()->carrier() ?? 'вывозит логистика' }}</x-ui.state>
            @endif
            </div>
            <span class="flex shrink-0 items-center gap-1">
                @if ($sheet && ! $lane)
                    <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="pickup-{{ $offer->number }}:open">Кто забирает</button>
                @endif
                @unless ($handover->park)<button type="button" class="edit-card-toggle" data-edit-card-target="button" data-action="edit-card#toggle" @if ($noContact) data-idle="Добавить" @endif>{{ $editing ? 'Готово' : ($noContact ? 'Добавить' : 'Изменить') }}</button>@endunless
            </span>
        </div>
        @if ($handover->park)
            {{-- Машина на нашей парковке: забирают по пропуску сделки, контакт страхователя ни при чём (18.10.2026). --}}
            <x-deal.park-release :deal="$deal" :vehicle="$handover->park"/>
        @else
        <div data-edit-card-target="view" @if ($editing) hidden @endif>
            @if (count($listed) > 1)
                <div class="mt-3 grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-2.5 leading-snug">
                    @foreach ($listed as $c)
                        <div class="min-w-0"><div class="field-label">{{ $loop->first ? 'Владелец' : 'Ещё контакт' }}</div><div class="mt-0.5 break-words">{{ $c['name'] ?: '—' }}</div></div>
                        <div class="min-w-0">@if ($c['phone'])<div class="field-label">Телефон</div><x-ui.tel :value="$c['phone']" :text="$c['phone']" class="mt-0.5 block w-fit"/>@endif</div>
                    @endforeach
                    @if ($offer->inspection_address)<div class="col-span-2 min-w-0"><div class="field-label">Адрес</div><div class="mt-0.5 break-words">{{ $offer->inspection_address }}</div></div>@endif
                </div>
            @elseif (! $empty)<div class="mt-3 grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-2.5 leading-snug">
                @if ($offer->insured_name)<div class="min-w-0"><div class="field-label">Владелец</div><div class="mt-0.5 break-words">{{ $offer->insured_name }}</div></div>@endif
                @if ($offer->insured_phone)<div class="min-w-0"><div class="field-label">Телефон</div><x-ui.tel :value="$offer->insured_phone" :text="$offer->insured_phone" class="mt-0.5 block w-fit"/></div>@endif
                {{-- Второй телефон владельца (19.10.2026) — тем же видом, под первым. --}}
                @if ($offer->insured_phone2)<div class="col-start-2 min-w-0"><div class="field-label">Ещё телефон</div><x-ui.tel :value="$offer->insured_phone2" :text="$offer->insured_phone2" class="mt-0.5 block w-fit"/></div>@endif
                @if ($offer->inspection_address)<div class="col-span-2 min-w-0"><div class="field-label">Адрес</div><div class="mt-0.5 break-words">{{ $offer->inspection_address }}</div></div>@endif
            </div>@endif
            {{-- Видит ли его менеджер и «Показать менеджеру» — прямо под контактом (15.11.2026). --}}
            <x-deal.contact-shown :deal="$deal" class="mt-3"/>
        </div>
        <div data-edit-card-target="edit" @unless ($editing) hidden @endunless>
            <form method="post" action="/offers/{{ $offer->number }}" id="{{ $form }}" class="mt-3 grid grid-cols-1 gap-3 {{ $compact ? '' : 'sm:grid-cols-2' }}" data-controller="save-bar">
                @csrf @method('put')
                <input type="hidden" name="_form" value="{{ $form }}">
                {{-- Владелец списком контактов — тот же блок, что в шторке «Поставщик согласовал» (17.11.2026). --}}
                <div class="{{ $compact ? '' : 'sm:col-span-2' }}"><x-route.contacts :contacts="$contacts" :labels="['Владелец', 'Телефон']" :id="'handover-'.$deal->id"/></div>
                <x-ui.field name="inspection_address" label="Адрес" :value="$offer->inspection_address" span="sm:col-span-2" id="handover-address-{{ $deal->id }}"/>
                <x-ui.save-bar class="sm:col-span-2" :page="! $compact"/>
            </form>
        </div>
        @endif
    </section>
@endif

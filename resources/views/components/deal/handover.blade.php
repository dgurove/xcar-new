{{-- Получение автомобиля в CRM (04.10.2026): кто забирает ТС у владельца и с кем говорить — те же факты, что менеджер
     видит на своей странице сделки (`Offers\Handover`). Владелец, телефон и адрес — поля предложения: письмо вендора
     заполняет их само (`TakeContactFromLetter`), здесь их правят (их же читает вывоз в логистике). Кто забирает — та же шторка
     «Кто вывозит» дорожки «Вывоз».
     compact — карточка строки (раздел), иначе — карточка страницы сделки; lane — внутри дорожки «Вывоз» редактора
     (06.10.2026): без своего заголовка и «Кто забирает» — это «⋯» самой дорожки.
     Контакт — текстом, «Изменить / Готово» ставит на его место поля (07.10.2026, владелец: «слишком много полей, человек
     путается»; `edit_card_controller`, как ТС и цены редактора). С 07.12.2026 правку открывает строка владельца, «Готово» — только в
     правке; пусто — строка «не указан», ошибка — сразу поля. --}}
@props(['deal', 'compact' => false, 'lane' => false])
@php
    $offer = $deal->offer;
    $handover = \App\Offers\Handover::for($deal, staff: true);
    $sheet = $offer->pickup()?->isOpen() && ! $offer->pickedUp();
    $keys = ['insured_name', 'insured_phone', 'insured_phone2', 'inspection_address'];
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
            {{-- В дорожке слева только «Владелец» — без запаса ширины, иначе «Показать менеджеру» справа падало строкой ниже. --}}
            <div @class(['flex flex-1 flex-wrap items-center gap-x-3 gap-y-1.5', $lane ? 'min-w-0' : 'min-w-[min(100%,14rem)]'])>
            {{-- В дорожке «Вывоз» своего заголовка нет — подписью, чей контакт: иначе «Добавить» висело одно (03.11.2026). --}}
            @if ($lane)<span class="list-cap !px-0 !pb-0">Владелец</span>@else<h2 class="{{ $compact ? 'detail-section !mb-0' : 'box-title' }}">Получение автомобиля</h2>@endif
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
                {{-- Вне правки кнопки нет — правку открывает строка владельца; в правке — «Готово» (`.owner-done`, по `data-editing`). --}}
                {{-- Видит ли менеджер контакт — словом справа от «Владелец» (07.12.2026, макет В2); в правке его нет (`.owner-seen`). --}}
                @if ($lane && ! $handover->park)<x-deal.contact-shown :deal="$deal" as="link"/>@endif
                @unless ($handover->park)<button type="button" class="edit-card-toggle owner-done" data-edit-card-target="button" data-action="edit-card#toggle">{{ $editing ? 'Готово' : 'Изменить' }}</button>@endunless
            </span>
        </div>
        @if ($handover->park)
            {{-- Машина на нашей парковке: забирают по пропуску сделки, контакт страхователя ни при чём (18.10.2026). --}}
            <x-deal.park-release :deal="$deal" :vehicle="$handover->park"/>
        @else
        <div data-edit-card-target="view" @if ($editing) hidden @endif>
            {{-- Владелец — строкой, как «Покупатель» (07.12.2026, владелец: «не „Контакт владельца“, а „Владелец“, как „Покупатель“: иконку
                 и номера телефонов»): значок, имя, под ним номера (`x-ui.tels`: «Скопировать / Позвонить») и адрес; контактов несколько —
                 строка на каждого. Строка — не кнопка (номер в кнопке не нажать): правку открывает кнопка имени, растянутая на строку
                 (`.buyer-pick`). Нет никого — «не указан» красным. --}}
            @unless ($lane)<div class="list-cap !px-0 mt-3 flex items-baseline justify-between gap-3"><span>Владелец</span><x-deal.contact-shown :deal="$deal" as="link"/></div>@endunless
            <div @class(['list', 'mt-2' => $lane, 'list-solo' => count($listed) < 2])>
                {{-- Без записанного списка второй телефон (`insured_phone2`) — того же человека: одной строкой. --}}
                @forelse ($listed ?: array_slice($contacts, 0, 1) as $c)
                    @php
                        // Номер — всегда `x-ui.tels` второй строкой, даже без имени: в кнопке имени его не скопировать и не набрать.
                        // Повтор второго телефона снимает `Phone::list` (сравнивает нормализованные, а не как записано).
                        $phones = implode(', ', array_filter([$c['phone'], $listed ? null : $offer->insured_phone2]));
                        $place = $loop->first ? $offer->inspection_address : null;
                    @endphp
                    <div class="row buyer-row">
                        <x-ui.icon name="person" class="size-5 shrink-0 text-ink-dim"/>
                        <span class="min-w-0 flex-1">
                            <button type="button" @class(['buyer-pick block w-full truncate text-left', 'text-ink-muted' => ! $c['name']]) data-action="edit-card#toggle">{{ $c['name'] ?: 'Без имени' }}</button>
                            {{-- Над кнопкой строки — только номера: адрес нажатием открывает правку, как остальная строка. --}}
                            @if ($phones !== '' || $place)<span class="row-sub">@if ($phones !== '')<span class="buyer-tels !mr-0"><x-ui.tels :value="$phones"/>@if ($place)<span class="text-ink-muted">, </span>@endif</span>@endif{{ $place }}</span>@endif
                        </span>
                        <x-ui.chevron/>
                    </div>
                @empty
                    <button type="button" class="row w-full text-left" data-action="edit-card#toggle">
                        <x-ui.icon name="person" class="size-5 shrink-0 text-ink-dim"/>
                        <span class="min-w-0 flex-1"><span class="block text-danger">не указан</span>@if ($offer->inspection_address)<span class="row-sub">{{ $offer->inspection_address }}</span>@endif</span>
                        <x-ui.chevron/>
                    </button>
                @endforelse
            </div>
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

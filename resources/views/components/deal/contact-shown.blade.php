{{-- Видит ли менеджер сделки контакт для получения (15.11.2026, владелец: «админы постоянно спрашивают, как менеджеру эти контакты
     показать»; 25.11.2026 по BMW X5 915891/2026: «менеджер тупо не видит контакты, не понимает, откуда вывозить, кому звонить»).
     С 25.11.2026 — окном «Что видит менеджер» (`x-deal.manager-view`, `ManagerView`): контакт — живой, из карточки; не показан —
     строка дела «Показать контакты менеджеру» (окно с контактом, отмеченным к показу; пуст — карандаш «Контакт»), показан —
     «Менеджер видит контакт» (кого именно). `as`: `block` — под контактом в «Вывозе» (`x-deal.handover`), `task` — строкой дела в шаге
     (`x-route.who`, вместо «Ждём менеджера», когда ход наш — `ContactDue`). `sub` — вторая строка дела. `?contact=1` (ссылка дела из
     списков) открывает окно сразу. Только тем, кто ведёт сделки.
     Показывать нечего (07.12.2026, владелец: «почему светит „Показать контакты менеджеру“, если нету нихуя?») — ни контакта в
     карточке (`OwnerContacts::of`), ни письма с ним (`Disclosures::contactLetters`): под контактом строки нет (там «Добавить»), в шаге —
     «Контакта владельца нет», окно то же, с карандашом «Контакт».
     `link` — словом справа от подписи «Владелец» в «Вывозе» (07.12.2026, владелец выбрал макет В2: строка «Показать контакты
     менеджеру» под контактом — «халтурный дизайн»): не показан — оранжевым «Показать менеджеру» с перечёркнутым глазом, показан —
     «видит Роман К.» лаймом, забрали — «видел …» серым; нажатие — то же окно. Показывать нечего — ничего. --}}
@props(['deal', 'as' => 'block', 'sub' => null, 'danger' => false])
@php
    use App\Offers\ContactDue;
    use App\Offers\ManagerView;
    $live = $deal->buyer_id && $deal->isActive() && ! $deal->isGarage() && auth()->user()?->canEditDeals();
    $shownAt = $live ? ContactDue::shownAt($deal) : null;
    $open = $live && ! $deal->offer->pickedUp();
    $seen = $shownAt ? collect(ManagerView::contacts($deal))->map(fn ($c) => implode(', ', array_filter([$c['name'], $c['phone']])))->first() : null;
    $nothing = $live && ! $shownAt && ! \App\Cars\OwnerContacts::of($deal->offer) && \App\Offers\Disclosures::contactLetters($deal)->isEmpty();
    $id = 'manager-view-contact-'.$as.'-'.$deal->id;
@endphp
@if ($as === 'link')
    @if ($live && ! $nothing)
        @php $who = $deal->buyer?->shortName() ?? 'менеджер'; @endphp
        <x-deal.manager-view :deal="$deal" :id="$id" :focus="$shownAt ? null : ManagerView::CONTACT">
            <button type="button" {{ $attributes->class(['owner-seen list-cap-act', '!text-urgent' => ! $shownAt, '!text-ink-muted !font-normal' => $shownAt && ! $open, '!font-normal' => $shownAt && $open]) }} data-action="sheet#open">
                <x-ui.icon :name="$shownAt ? 'show' : 'hide'" class="size-3.5 shrink-0"/>{{ ! $shownAt ? 'Показать менеджеру' : ($open ? 'видит '.$who : 'видел '.$who) }}
            </button>
        </x-deal.manager-view>
    @endif
@elseif ($live && (! $shownAt || $open || $as === 'block') && ! ($nothing && $as === 'block'))
    @if ($shownAt && ! $open)
        <p {{ $attributes->class('text-sm text-ink-muted') }}>Менеджер видел контакт с <span class="nums">{{ \App\Support\Ago::day($shownAt) }}</span></p>
    @else
        <div {{ $attributes->class($as === 'task' ? '' : 'contents') }}>
            <x-deal.manager-view :deal="$deal" :id="$id" :focus="$shownAt ? null : ManagerView::CONTACT" :open="$as === 'task' && ! $shownAt && request()->boolean('contact')">
                @if ($shownAt)
                    <x-route.task-row icon="person">
                        Менеджер видит контакт
                        <x-slot:sub>{{ $seen ?: 'с '.\App\Support\Ago::day($shownAt) }}</x-slot:sub>
                    </x-route.task-row>
                @elseif ($nothing)
                    <x-route.task-row icon="person" urgent :danger="$danger">
                        Контакта владельца нет
                        <x-slot:sub>{!! $sub ?? 'узнать у поставщика и вписать' !!}</x-slot:sub>
                    </x-route.task-row>
                @else
                    <x-route.task-row icon="person" urgent :danger="$danger">
                        Показать контакты менеджеру
                        @if ($sub)
                            <x-slot:sub>{!! $sub !!}</x-slot:sub>
                        @endif
                    </x-route.task-row>
                @endif
            </x-deal.manager-view>
        </div>
    @endif
@endif

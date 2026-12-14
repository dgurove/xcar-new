{{-- «Отправить реквизиты» поставщику — сначала выбор, чьи (12.12.2026, владелец по ГАЗ 2824NE: Альфе ушёл паспорт покупателя, а в CRM
     стоял Р.О.С.; «при нажатии — окно с выбором: реквизиты Р.О.С. или покупателя, и что выбрали, то и ставить железно в сделке»).
     Выбор есть (`ChooseRequisites::offers`: поставщик выставляет счёт, у него и Р.О.С., и «Напрямую», по деньгам не двигались) — шторка
     строками вариантов, нажатие ставит схему (`POST /work/deals/{id}/requisites`) и открывает окно письма шаблоном реквизитов
     (`letters`); вариант без данных — серым с причиной, у покупателя — «Заполнить». Выбора нет — сразу окно письма (`url`), как было.
     Одна дверь для шага реквизитов (`x-route.path`), письма поставщика (`x-mail.letter`). --}}
@props(['deal', 'url', 'label' => 'Отправить реквизиты', 'icon' => 'send'])
@php
    use App\Offers\Actions\ChooseRequisites;
    $choose = auth()->user()?->canEditDeals() && ChooseRequisites::offers($deal);
    // Шторок на странице бывает несколько (шаг, письмо, окно поверх страницы) — своё имя у каждой.
    $sid = 'requisites-'.$deal->id.'-'.substr(md5($label.$url.$attributes->get('class')), 0, 6);
    $number = $deal->offer?->number;
@endphp
@if (! $choose)
    <x-mail.window-button :url="$url" :icon="$icon" :label="$label" {{ $attributes }}/>
@else
    <div data-controller="sheet" class="contents">
        <button type="button" data-action="sheet#open" {{ $attributes->merge(['class' => 'btn '.(str_contains((string) $attributes->get('class'), 'btn-accent') ? '' : 'btn-quiet')]) }}><x-ui.icon :name="$icon" class="size-5"/>{{ $label }}</button>
        <x-ui.sheet :id="$sid" title="Чьи реквизиты отправить" center>
            {{-- Строки вариантом А (12.12.2026, владелец выбрал из макетов: «в приложениях иконка слева»): кружок значка (здание у нашего
                 юрлица, аватар покупателя), название и подпись, справа «›», у выбранного — галка; линия от текста. --}}
            <div class="list">
                @foreach (ChooseRequisites::options($deal) as $o)
                    @php
                        $person = $o['who'] === 'buyer' ? $deal->contract?->buyer : null;
                        $icon = $o['who'] === 'buyer' ? ($person ? null : 'person') : 'company';
                    @endphp
                    @if ($o['gap'] && $o['who'] === 'buyer' && $number)
                        {{-- Данных покупателя нет — строка ведёт в его шторку (кнопки справа в строке не ставим). --}}
                        <a href="/offers/{{ $number }}?buyer=1#invoice-buyer" class="row w-full" data-turbo-frame="_top">
                            @if ($person)<x-ui.row-icon><x-ui.avatar :user="$person" :size="36"/></x-ui.row-icon>@else<x-ui.row-icon :name="$icon"/>@endif
                            <span class="min-w-0 flex-1"><span class="block break-words text-ink-muted">{{ $o['title'] }}</span><span class="row-sub">{{ $person ? $o['gap'].', заполнить' : 'Не выбран, заполнить' }}</span></span>
                            <x-ui.chevron/>
                        </a>
                    @elseif ($o['gap'])
                        <div class="row w-full"><x-ui.row-icon :name="$icon ?? 'person'"/><span class="min-w-0 flex-1"><span class="block break-words text-ink-muted">{{ $o['title'] }}</span><span class="row-sub">{{ $o['gap'] }}</span></span></div>
                    @else
                        @php
                            // Покупатель с непроверенными реквизитами — проверка на странице машины (`DealController::requisites`), туда и уходим.
                            $check = $o['who'] === 'buyer' && $deal->contract?->needsBuyerCheck();
                            $chosen = $o['now'] && $deal->scheme_fixed_at;
                        @endphp
                        <form method="post" action="/work/deals/{{ $deal->id }}/requisites" class="contents" @if ($check) data-turbo-frame="_top" @endif
                            @if ($o['warn'] ?? null) data-turbo-confirm="Заполнены не все данные: {{ $o['warn'] }}. Отправить реквизиты?" data-turbo-confirm-label="Отправить" @endif>
                            @csrf
                            <input type="hidden" name="who" value="{{ $o['who'] }}">
                            <input type="hidden" name="letters" value="{{ $url }}">
                            <button class="row w-full cursor-pointer text-left">
                                @if ($person)<x-ui.row-icon><x-ui.avatar :user="$person" :size="36"/></x-ui.row-icon>@else<x-ui.row-icon :name="$icon"/>@endif
                                <span class="min-w-0 flex-1"><span class="block break-words">{{ $o['title'] }}</span><span class="row-sub">{{ ($o['warn'] ?? null) ? 'Заполнено не всё: '.$o['warn'] : ($check ? 'Сначала проверить реквизиты' : $o['sub']) }}</span></span>
                                @if ($chosen)<x-ui.icon name="selected" class="size-5 shrink-0 text-accent-text"/>@else<x-ui.chevron/>@endif
                            </button>
                        </form>
                    @endif
                @endforeach
            </div>
            @error('requisites')<p class="field-error mt-2">{{ $message }}</p>@enderror
        </x-ui.sheet>
    </div>
@endif

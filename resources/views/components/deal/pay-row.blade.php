{{-- Одна оплата сделки строкой, вся она — в своей шторке (27.12.2026, владелец выбрал вариант Б макета `notes/mockups/pay-cards-2026-12-27.html`:
     «так нравится гораздо больше»). Строка: что оплачивают (`name`), чем (`ways`, `way`) или состояние (`state`), сколько осталось (`left`).
     Шторка: остаток строкой обычным весом (27.12.2026, владелец о крупной сумме по центру с серой подписью: «нейрослоп»), способы списком с галкой, под ними содержимое выбранного (слоты `link`, `bill`, `cash`, кнопка — в `.sheet-foot`), файлы
     оплаченного (`files`), а под кнопкой — сколько уже отдали полосой и прежние оплаты строками, как операции в банке (`history`; `paid` — сколько пришло,
     `got` — слово; 27.12.2026, владелец: «не сверху полоску, а снизу, не прятать и не мелко»). Частью оплачено — «оплачено N ₽» и полоса и в строке. `until` — до какого дня ждут. Способ один — без списка. Выбор ничего не меняет в базе. Показывать нечего — просто строка.
     Нажимается — всегда с «›» и шкалой, и пустой тоже; нечего открыть — сумма спокойная, подписью чего ждать (`wait`: «Ждём счёт поставщика»), а не способ
     оплаты (27.12.2026, владелец: «не очевидно, что строка кликабельна»). Одна на «ТС» и «Услуги подбора» у менеджера и в CRM. --}}
@props(['id', 'name', 'title', 'left' => null, 'total' => null, 'done' => false, 'ways' => [], 'way' => null, 'state' => null, 'until' => null, 'late' => false,
    'open' => false, 'event' => null, 'link' => null, 'bill' => null, 'cash' => null, 'files' => null, 'history' => null, 'paid' => 0, 'got' => 'Оплачено', 'wait' => null])
@php
    use App\Support\Money;
    $filled = fn ($slot) => $slot !== null && trim((string) $slot) !== '';
    $panes = array_filter(array_intersect_key(['link' => $link, 'bill' => $bill, 'cash' => $cash], $ways), $filled);
    $way = isset($panes[$way ?? '']) ? $way : array_key_first($panes);
    // Есть из чего выбирать — строка говорит, что выбрано (28.12.2026, владелец: «Выбран счёт-договор»), способ один — просто им.
    $chosen = ['link' => 'Выбрана ссылка на оплату', 'bill' => 'Выбран '.mb_lcfirst(str_replace('По счёту', 'счёт', $ways['bill'] ?? '')), 'cash' => 'Выбрана оплата наличными'];
    $word = fn (string $k) => (count($panes) > 1 ? $chosen[$k] : $ways[$k]).($until ? ', до '.$until->format('d.m') : '');
    $sub = $state ?? (isset($ways[$way ?? '']) ? $word($way) : (reset($ways) ?: null));
    $part = ! $done && $total && $paid > 0 && $left !== null;
    $sub = $part && $state === null ? mb_strtolower($got).' '.Money::rub($paid) : $sub;
    $width = $part ? max(2, min(100, round($paid / $total * 100, 1))) : 0;
    $body = $panes || $filled($history) || $filled($files);
    $idle = ! $body && $wait !== null;
    $sub = $idle && $state === null ? ($wait ?: null) : $sub;
    $sub = $sub ? mb_ucfirst($sub) : null;
    $scale = $part || ($body && ! $done && $total && $left && $state === null);
    $sum = $left === null ? '' : Money::rub($done ? ($total ?? $left) : $left);
    $icons = ['link' => 'card', 'bill' => 'document', 'cash' => 'cash'];
@endphp
@php ob_start(); @endphp
    <span class="min-w-0 flex-1"><span class="pay-line-title block">{{ $name }}</span>@if ($sub)<span id="{{ $id }}-way" @class(['row-sub', 'text-danger' => $late && ! ($part && $state === null)])>{{ $sub }}</span>@endif</span>
    <span @class(['pay-line-sum nums', 'is-calm' => $done || $left === null || $idle])>{{ $sum }}</span>
    @if ($done)<x-ui.icon name="selected" class="size-4 shrink-0 text-accent"/>@elseif ($body)<x-ui.chevron/>@endif
    @if ($scale)<span class="pay-bar"><span style="width: {{ $width }}%"></span></span>@endif
@php $line = trim(ob_get_clean()); @endphp
@if ($body)
    <div class="contents" data-controller="sheet" @if ($event) data-action="{{ $event }}:open@window->sheet#open" @endif>
        <button type="button" class="row pay-line w-full text-left" data-action="sheet#open" aria-haspopup="dialog" aria-controls="{{ $id }}">{!! $line !!}</button>
        <x-ui.sheet :id="$id" :title="$title" :open="$open">
            <div class="pay-body" data-controller="reveal" @if (! $state && ! $part) data-reveal-label-selector-value="#{{ $id }}-way" @endif>
                @if ($sum)<div class="pay-got"><span>{{ $done ? $got : ($part ? 'Осталось' : 'К оплате') }}</span><span class="nums">{{ $sum }}</span></div>@endif
                @if (count($panes) > 1)
                    <div class="list" role="radiogroup" aria-label="Способ оплаты">
                        @foreach (array_keys($panes) as $key)
                            <label class="row row-check">
                                <x-ui.row-icon :name="$icons[$key]"/>
                                <span class="min-w-0 flex-1">{{ $ways[$key] }}</span>
                                <span class="check"><input type="radio" name="{{ $id }}-way" value="{{ $key }}" @checked($key === $way) data-action="reveal#pick" data-reveal-label="{{ $word($key) }}"></span>
                            </label>
                        @endforeach
                    </div>
                @endif
                @foreach ($panes as $key => $pane)
                    <div data-reveal-target="pane" data-reveal-key="{{ $key }}" @if ($key !== $way) hidden @endif>{{ $pane }}</div>
                @endforeach
                @if ($filled($files))<div class="list">{{ $files }}</div>@endif
                @if ($filled($history))
                    <section class="pay-history">
                        @if ($part)
                            <div class="pay-got"><span>{{ $got }}</span><span class="nums">{{ Money::nums($paid) }} <span class="text-ink-muted">из {{ Money::rub($total) }}</span></span></div>
                            <span class="pay-bar"><span style="width: {{ $width }}%"></span></span>
                        @endif
                        <div class="list">{{ $history }}</div>
                    </section>
                @endif
            </div>
        </x-ui.sheet>
    </div>
@else
    <div class="row pay-line">{!! $line !!}</div>
@endif

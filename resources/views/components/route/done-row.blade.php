{{-- Пройденное в пути сделки строкой решения (24.11.2026, владелец: «написано, что Андрей решил или менеджер решил, а ЧТО РЕШИЛ —
     никак не посмотреть»): исход («Время согласовано»), что решили (`Workflow\ExitWhat`: время, адрес, поля сотрудника, платёжка).
     С 05.12.2026 (вид В3, владелец выбрал из макетов) — одной строкой: галка, исход, справа дата, что решили — второй строкой серым (14.12.2026); кто решил
     («за менеджера», если сотрудник за него) — подсказкой строки. Подпункты текущего шага и пройденные блоки. --}}
@props(['name', 'what' => [], 'at' => null, 'by' => null, 'for' => null])
@php $who = trim(($by ?? '').($by && $for === 'manager' ? ' за менеджера' : '').($by && $at ? ', ' : '').($at ? \App\Support\Ago::at($at, true, words: false) : '')); @endphp
<li class="substep substep--done" @if ($who !== '') title="{{ $who }}" @endif>
    <span class="substep-check" aria-hidden="true"><x-ui.icon name="done" class="size-2.5"/></span>
    <span class="substep-title">{{ $name }}@if ($what) <span class="substep-what">{{ implode(', ', $what) }}</span>@endif</span>
    @if ($at)<span class="substep-meta nums">{{ \App\Support\Ago::day($at) }}</span>@endif
    {{ $slot }}
</li>

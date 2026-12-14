{{-- Документ сделки строкой — один вид у счетов, договоров и платёжки (16.11.2026, владелец: «почему счета по-разному выглядят в
     первом и втором блоках? у счетов и договоров иконка скачивания, а не „›“»): название и серым дата («Счёт поставщика от 16.11»), второй
     строкой — слот (сумма, откуда, состояние), справа «Скачать» и слот `acts` (крестик). С 05.12.2026 — обёртка над `x-ui.file`, своей
     разметки нет (владелец: «тысячи одинаковых дубликатов»). Нажатие по строке — просмотр в шторке документов; без файла
     (`download` = false) — строка ведёт по `href`. Свой выбор скачивания (договор: Word или PDF, `x-deal.dkp-download`) — слот `dl`. Вес файла
     здесь не пишется (14.12.2026): вторая строка — сумма и состояние, «86 КБ 1 022 762 ₽» читалось двумя суммами; `bytes` принимается. --}}
@props(['href', 'title', 'date' => null, 'name' => 'document.pdf', 'mime' => 'application/pdf', 'bytes' => null, 'download' => true, 'file' => null])
@php $file = $file ?? $title.($date ? ' от '.$date : '').'.'.(pathinfo($name, PATHINFO_EXTENSION) ?: 'pdf'); @endphp
<x-ui.file :href="$href" :name="$name" :mime="$mime" :title="$title" :date="$date" :file="$file" :page="! $download"
    :download="$download && ! isset($dl)" {{ $attributes->class('row') }}>
    @if ($slot->isNotEmpty())
        <x-slot:under><span class="row-sub">{{ $slot }}</span></x-slot:under>
    @endif
    @if ($download && isset($dl)){{ $dl }}@endif
    {{ $acts ?? '' }}
</x-ui.file>

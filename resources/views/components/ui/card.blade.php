{{-- Секция содержимого: белая карточка со скруглением 24, вложенная — 16 на surface-2. Заголовок — подписью раздела
     (.box-title: мелко и серым, как у группы в приложении), крупным остаётся содержимое. count — число рядом с заголовком,
     слот chips — чипы справа от заголовка (срок этапа, перевозчик), actions — у правого края («···»).
     fold — путь шагами (`.steps`) свёрнут до прошлого, текущего и следующего, заголовок — кнопка «Ход сделки 6 из 9 ›», «⋯» текущего шага — в углу карточки
     (`steps_fold_controller`, 01.12.2026, владелец). --}}
@props(['title' => null, 'nested' => false, 'count' => null, 'fold' => false])
<section {{ $attributes->merge(['class' => ($nested ? 'box-nested' : 'box').($fold ? ' steps-fold' : '')]) }} @if ($fold) data-controller="steps-fold" @endif>
    @if ($title)
        <div class="box-head flex flex-wrap items-center gap-x-3 gap-y-1.5">
            @if ($fold)
                {{-- «Ход сделки 4 из 7 ›» — счёт у заголовка, а в углу карточки — «⋯» текущего шага (01.12.2026, владелец). --}}
                <h2 class="{{ $nested ? '' : 'box-title' }}"><button type="button" class="steps-fold-toggle" data-steps-fold-target="button" data-action="steps-fold#toggle" aria-expanded="false">{{ $title }}<span class="steps-fold-count nums" data-steps-fold-target="count"></span><x-ui.icon name="chevron-right" class="steps-fold-chev size-4"/></button></h2>
                <span class="steps-fold-menu" data-steps-fold-target="menu"></span>
            @else
                <h2 class="{{ $nested ? '' : 'box-title' }}">{{ $title }}@if ($count !== null) <span class="nums font-normal">{{ $count }}</span>@endif</h2>
            @endif
            @if (isset($chips) && trim($chips) !== '')<div class="flex flex-wrap items-center gap-1.5">{{ $chips }}</div>@endif
            @if (isset($actions) && trim($actions) !== '')<div class="-my-1 ml-auto flex items-center">{{ $actions }}</div>@endif
        </div>
    @endif
    {{ $slot }}
</section>

{{-- Путь шагами без своей карточки (окно вывоза и страница рейса логистики, дело ТС на парковке) — свёрнут, как «Ход сделки ›» в CRM
     (`x-ui.card fold`, `steps_fold_controller`, 01.12.2026, владелец: «и в парковке, и в логистике»): заголовок — кнопка со стрелкой,
     «Ход вывоза 3 из 7 ›», «⋯» текущего шага — справа в строке заголовка, видны прошлый, текущий и следующий шаги. --}}
@props(['title'])
<div {{ $attributes->class('steps-fold') }} data-controller="steps-fold">
    <div class="steps-fold-head">
        <h3 class="list-head !pb-0"><button type="button" class="steps-fold-toggle" data-steps-fold-target="button" data-action="steps-fold#toggle" aria-expanded="false">{{ $title }}<span class="steps-fold-count nums" data-steps-fold-target="count"></span><x-ui.icon name="chevron-right" class="steps-fold-chev size-4 text-ink-muted"/></button></h3>
        <span class="steps-fold-menu" data-steps-fold-target="menu"></span>
    </div>
    {{ $slot }}
</div>

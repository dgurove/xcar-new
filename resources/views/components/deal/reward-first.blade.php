{{-- Вознаграждение не назначено — счёт, ссылку и договор не отправить (`Deal::rewardBlocks`, 07.12.2026): вместо «Отправить менеджеру»
     — «Назначить вознаграждение», шторка денег сделки (11.12.2026, Алина жала «Отправить», сервер молча отказывал). `pill` — маленькой
     справа в строке. --}}
@props(['deal', 'pill' => false])
<button type="button" {{ $attributes->class(['btn btn-accent', 'btn-xs ml-1' => $pill, 'btn-s w-full gap-2' => ! $pill]) }} data-controller="emit" data-action="emit#send" data-emit-event-param="deal-money-{{ $deal->id }}:open">{{ $pill ? 'Назначить' : 'Назначить вознаграждение' }}</button>

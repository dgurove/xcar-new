{{-- Кто и куда — строками группы, как Настройки iOS (18.10.2026, владелец: «сырая вёрстка»): логист (если вывоз через
     него), исполнитель, куда везти с дальностью, комментарий. Подпись мелко сверху, значение под ней; строка, которую можно
     поменять, — нажатием открывает окно (`who` — событие окна «Кто вывозит» / исполнителя, `where` — «Куда везти»; null —
     только показ). Без обёртки `.list` — встаёт в группу карточки рядом с владельцем и «Где забрать». `brief` — исполнителю
     (владелец 18.10.2026: «упростить ему интерфейс»): только куда везти и комментарий, кто он и его логист — не нужно. --}}
@props(['t', 'me' => null, 'logist' => null, 'who' => null, 'where' => null, 'comment' => null, 'brief' => false, 'route' => false, 'named' => true, 'lane' => false, 'compact' => false])
@php
    $row = function (string $label, string $value, ?string $sub, ?string $event, string $tone = '') {
        $body = '<span class="min-w-0 flex-1"><span class="block text-sm text-ink-muted">'.e($label).'</span>'
            .'<span class="block break-words '.$tone.'">'.e($value).'</span>'
            .($sub ? '<span class="block text-sm text-ink-muted">'.e($sub).'</span>' : '').'</span>';

        return $event
            ? '<button type="button" class="row w-full items-center gap-4 text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="'.e($event).'">'.$body.'<svg viewBox="0 0 24 24" class="size-5 shrink-0 text-ink-dim" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></button>'
            : '<div class="row items-center gap-4">'.$body.'</div>';
    };
    $mine = fn (?\App\Users\User $u) => $u && $me && $u->is($me) ? 'вы' : $u?->shortName();
    $manager = $t->isSelfPickup();
    // named=false — окно машины CRM: менеджер назван в шапке, здесь «Менеджеру» / «В гараж» (12.11.2026).
    $dest = $t->routeLabel($named);
@endphp
{{-- Забрал аукцион (20.10.2026) — ни исполнителя, ни «куда»: шаг один, «Забрал аукцион». --}}
@if ($t->channel !== \App\Logistics\Channel::Auction)
@if ($t->logist && ! $brief)
    {!! $row('Логист', $mine($t->logist), null, $logist) !!}
@endif
{{-- Забирает менеджер сам — в окне вывоза тоже строкой, нажатием «Кто вывозит» (30.11.2026: сменить его было негде, только
     «Снять исполнителя» и выбрать заново). В дорожке CRM он назван шагом и шапкой. --}}
@if ($manager && ! $brief && ! $lane && $t->executor)
    {!! $row('Исполнитель', $t->executor->shortName().' сам', null, $who) !!}
@endif
{{-- Маршрут из отрезков (`x-logistics.route`, 20.10.2026) сам показывает исполнителей и «куда» — здесь их нет. --}}
@if (! $manager && ! $brief && ! $route)
    {{-- Вывоз закончен — пустой исполнитель уже не дело: серым «не указан», без оранжевого (12.11.2026). --}}
    @php $done = $t->state === \App\Logistics\TransportState::Delivered; @endphp
    {{-- Исполнителя нет — строки нет: выбрать его — шаг «Кто вывозит» ниже (15.11.2026: «не определено» трижды). Выбирает
         логист — серым, это ответ, а не дело. --}}
    @php $choosing = $t->logist && ! ($me && $t->hasLogist($me)); @endphp
    @if (! $lane)
        {!! $row('Исполнитель', $mine($t->executor) ?? ($done ? 'не указан' : ($choosing ? 'выбирает логист' : ($t->undecided ? 'не определено' : 'не выбран'))), null, $who, $t->executor || $done ? '' : 'text-urgent') !!}
    @elseif ($t->executor || $done || $choosing)
        {!! $row('Исполнитель', $mine($t->executor) ?? ($done ? 'не указан' : 'выбирает логист'), null, $who, '') !!}
    @elseif ($compact)
        {{-- В окне лесенки «Кто вывозит» нет — выбрать его здесь, действием (лаймом), а не «не определено». --}}
        {!! $row('Исполнитель', 'Выбрать', null, $who, 'text-accent-text') !!}
    @endif
@endif
@if (($t->isPickup() || $t->from_depot_id) && ! $t->isOrder() && ! $route)
    {!! $row('Куда везти', $dest ?? 'пока неизвестно', $t->reach ? $t->reach->label() : null, $where, $dest ? '' : 'text-ink-muted') !!}
@endif
{{-- Комментарий — нажатием шторка (логисту и ведущим, `comment`); пустой — строка «Добавить». --}}
@if ($t->comment || $comment)
    @if ($comment)
        <button type="button" class="row w-full items-center gap-4 text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $comment }}">
            <span class="min-w-0 flex-1"><span class="block text-sm text-ink-muted">Комментарий</span><span class="block whitespace-pre-line break-words {{ $t->comment ? '' : 'text-accent-text' }}">{{ $t->comment ?? 'Добавить' }}</span></span>
            <x-ui.chevron/>
        </button>
    @else
        <div class="row"><span class="min-w-0"><span class="block text-sm text-ink-muted">Комментарий</span><span class="block whitespace-pre-line break-words">{{ $t->comment }}</span></span></div>
    @endif
@endif
@endif

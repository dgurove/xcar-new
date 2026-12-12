{{-- Лента переписки бота пачкой: дни, склейка подряд идущих одной стороны, пузыри (admin.telegram.message).
     Протокол chat_controller: data-seq — id строки журнала; «до N» с more — вверху есть старше. --}}
@php
    $prev = null;
    $list = collect($messages)->values();
    $whoOf = fn ($m) => $m->direction.':'.($m->author_id ?? 0);
    $glued = fn ($a, $b) => $a && $b && ! $a->isEvent() && ! $b->isEvent() && $whoOf($a) === $whoOf($b)
        && $a->created_at->toDateString() === $b->created_at->toDateString() && $a->created_at->diffInMinutes($b->created_at) < 5;
@endphp
@if (!empty($more))<div class="chat-more" data-chat-target="more" data-seq="{{ $messages->first()->id }}"></div>@endif
@foreach ($list as $i => $m)
    @php
        $day = $m->created_at->toDateString();
        $who = $whoOf($m);
        $cont = $glued($prev, $m);
        // Последнее в группе — с хвостиком, как в чатах (`chat/messages`, 12.12.2026).
        $end = ! $glued($m, $list[$i + 1] ?? null);
    @endphp
    @if (empty($single) && (!$prev || $prev->created_at->toDateString() !== $day))
        <x-chat.day :at="$m->created_at"/>
    @endif
    @include('admin.telegram.message', ['m' => $m, 'chat' => $chat, 'cont' => $cont, 'end' => $end, 'day' => $day, 'who' => $who])
    @php $prev = $m; @endphp
@endforeach

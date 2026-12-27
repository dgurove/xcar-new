{{-- Письмо ленты «Прочитать письма» (27.12.2026, `Offers\ReadLetters`): машина и на чём она стоит, что мы писали до того, само письмо целиком
     тем же видом, что везде (`x-mail.letter`), файлы. Карточка — свой фрейм: «Прочитано» сворачивает её в строку с «Вернуть», соседние не
     прыгают. «Вся переписка» — окно писем машины на этом письме. --}}
@props(['card', 'done' => null])
@php
    use App\Support\Ago;
    ['offer' => $offer, 'deal' => $deal, 'letter' => $m, 'before' => $before, 'after' => $after] = $card;
    $m->loadMissing(['addresses', 'attachments', 'author', 'account', 'thread.account', 'thread.offer.vendor', 'thread.vehicle', 'thread.candidate', 'thread.vendor']);
    $at = '/offers/'.$offer->number.'/letters?at='.$m->id;
    $base = '/tasks/letters/'.$m->id;
    $mail = auth()->user()->canCrmMail();
    $said = fn ($x) => \Illuminate\Support\Str::limit(\App\Offers\InsurerReplies::words($x) ?: 'письмо с файлами', 220);
    $where = implode(', ', array_filter([$card['stage'], $card['picked'] ? 'забрали '.Ago::day($card['picked']) : null]));
@endphp
<turbo-frame id="read-letter-{{ $m->id }}" class="read-card">
    @if ($done)
        <div class="read-done">
            <x-ui.icon name="done" class="size-4 shrink-0 text-ink-muted"/>
            <span class="min-w-0 flex-1 truncate">{{ $offer->title() }} <span class="text-ink-muted">{{ $offer->car?->claim_ref }}</span></span>
            <span class="read-done-word">{{ $done }}</span>
            @if ($done === 'Прочитано')<form method="post" action="{{ $base }}/back">@csrf<button class="text-accent-text">Вернуть</button></form>@endif
        </div>
    @else
        <a href="{{ \App\Support\Detail::url($offer->number, ['open' => \App\Offers\ReadLetters::STACK]) }}" class="read-car" data-detail-key="{{ $offer->number }}" data-detail-link data-turbo-frame="detail" data-turbo-prefetch="false">
            <span class="task-car-name">@if ($offer->vendor)<x-vendor.logo :vendor="$offer->vendor"/>@endif<span class="task-car-title">{{ $offer->title() }}</span>@if ($year = $offer->carRecord()->year)<span class="cell-year">{{ $year }}</span>@endif</span>
            <span class="task-car-sub">{{ $offer->car?->claim_ref }}@if ($where !== '') <span class="read-where">{{ $where }}</span>@endif</span>
        </a>
        @if ($before)<p class="read-ours"><span class="nums">Мы писали {{ Ago::day($before->date_at) }}:</span> {{ $said($before) }}</p>@endif
        <div data-controller="clamp" class="read-body">
            <div data-clamp-target="body" class="read-text"><x-mail.letter :message="$m" base="/work/mail" title="" open :car="false"/></div>
            <button type="button" class="read-more text-accent-text" data-clamp-target="more" data-action="clamp#open" hidden>Показать полностью{{ ($n = $m->files()->count()) ? ', внутри '.$n.' '.\App\Support\Plural::of($n, ['файл', 'файла', 'файлов']) : '' }}</button>
        </div>
        @if ($after)<p class="read-ours"><span class="nums">После этого мы писали {{ Ago::day($after->date_at) }}:</span> {{ $said($after) }}</p>@endif
        <div class="step-acts">
            <form method="post" action="{{ $base }}/read">@csrf<button class="btn btn-s btn-accent">Прочитано</button></form>
            @if ($mail)
                <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}">Вся переписка</button>
                <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}&reply=1">Ответить</button>
            @endif
        </div>
        <x-deal.letter-topic :deal="$deal" :message="$m" :topic="$card['topic']" :action="$base.'/topic'" button="read-topic text-sm text-accent-text"/>
    @endif
</turbo-frame>

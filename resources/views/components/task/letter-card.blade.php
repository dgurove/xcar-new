{{-- Машина ленты «Прочитать письма» (27.12.2026, `Offers\ReadLetters`) — модулями почты, как письмо справа во «Входящих»
     (`admin/mail/pane`; владелец: «у нас в почте уже красиво сделано»): тема, капсула машины (`x-car.pill`), вся переписка цепочкой
     (`x-mail.chain` с `read`). Своих блоков, логотипов и подписей здесь нет. Карточка — свой фрейм: «Прочитано» оставляет от неё
     капсулу с «Вернуть», соседние не прыгают. --}}
@props(['card', 'done' => null])
@php
    use App\Offers\ReadLetters;
    use App\Support\Ago;
    ['offer' => $offer, 'letters' => $letters, 'messages' => $messages, 'topics' => $topics] = $card;
    $act = fn (string $do) => '/tasks/letters/'.$offer->number.'/'.$do.'?letters='.$letters->pluck('id')->implode(',');
    $reply = fn ($m) => '/offers/'.$offer->number.'/letters?at='.$m->id.'&reply=1';
    $title = fn ($m) => \App\Mail\Chains\NodeTitle::who($m).', '.Ago::at($m->date_at, true);
    $photo = ['media' => $offer->mainPhoto(), 'cat' => $offer->category(), 'name' => $offer->titleWithYear()];
@endphp
<turbo-frame id="read-letter-{{ $offer->id }}" {{ $attributes->class('block') }}>
    @if ($done)
        <div class="max-lg:px-4 max-lg:py-3">
            <x-car.pill class="case-car case-car--loose mb-0" :media="$photo['media']" :cat="$photo['cat']" :name="$photo['name']" :sub="$done">
                @if ($done === 'Прочитано')<form method="post" action="{{ $act('back') }}">@csrf<button class="btn btn-s btn-quiet case-head-do">Вернуть</button></form>@endif
            </x-car.pill>
        </div>
    @else
        <article class="surface-group mail-pane">
            <h2 class="pane-title is-text">{{ \App\Mail\Topic::of($messages) ?? $offer->car?->claim_ref }}</h2>
            <x-car.pill class="case-car" :href="\App\Support\Detail::url($offer->number, ['open' => ReadLetters::STACK])" :data-detail-key="$offer->number" data-detail-link data-turbo-frame="detail" data-turbo-prefetch="false"
                :media="$photo['media']" :cat="$photo['cat']" :name="$photo['name']" :sub="$card['place']"/>
            <x-mail.chain :messages="$messages" base="/work/mail" :read="$card['open']" :beside="$card['beside']" :car="false"/>
            <div class="mt-4 flex items-center gap-2">
                <form method="post" action="{{ $act('read') }}">@csrf<button class="btn btn-s btn-accent">Прочитано</button></form>
                @if (auth()->user()->canCrmMail() && $letters->count() === 1)
                    <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $reply($letters[0]) }}">Ответить</button>
                @elseif (auth()->user()->canCrmMail())
                    {{-- Писем несколько, и люди в них бывают разные — сначала кому. --}}
                    <x-ui.more :id="'read-reply-'.$offer->id">
                        <x-slot:trigger><button type="button" class="btn btn-s btn-quiet" data-action="sheet#open" aria-haspopup="dialog" aria-controls="read-reply-{{ $offer->id }}">Ответить</button></x-slot:trigger>
                        @foreach ($letters as $m)
                            <button type="button" class="menu-item w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $reply($m) }}"><x-ui.icon name="reply" class="size-5"/>{{ $title($m) }}</button>
                        @endforeach
                    </x-ui.more>
                @endif
                <x-ui.more :id="'read-more-'.$offer->id">
                    @foreach ($letters as $m)
                        <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="read-topic-{{ $m->id }}:open"><x-ui.icon name="route" class="size-5"/>{{ $letters->count() > 1 ? 'Про другое: '.$title($m) : 'Это про другое…' }}</button>
                    @endforeach
                </x-ui.more>
            </div>
            @foreach ($letters as $m)<x-deal.letter-topic :deal="$offer->deal" :message="$m" :topic="$topics[$m->id]" :action="$act('topic')" :event="'read-topic-'.$m->id"/>@endforeach
        </article>
    @endif
</turbo-frame>

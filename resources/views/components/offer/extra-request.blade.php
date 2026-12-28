{{-- Доп. просьбы поставщику (17.11.2026; все просьбы машины с их ходом — `Offers\ExtraAsk`): раздел над письмами машины тем же
     заголовком, что у писем, «+ Доп. просьба» — у него (28.12.2026, владелец выбрал вариант А: «без кнопок»). Строка — что попросили и
     где сейчас (`ExtraAsk::status`), нажатие — окно писем на ответе, до него — на письме с просьбой. Решают просьбу в «Ходе сделки»
     (`x-route.extra-step`); закрытую ответом, где шага уже нет, возвращает «Вопрос не решён» в «⋯» последней строки. Ни просьб, ни
     писем — одна кнопка «Сделать доп. просьбу». --}}
@props(['offer'])
@php
    use App\Offers\ExtraAsk;
    $asks = ExtraAsk::where('offer_id', $offer->id)->orderByDesc('id')->with(['deal', 'decider', 'wanter'])->get();
    $n = $offer->number;
    $compose = '/work/mail/new?offer='.$n.'&extra=1';
    $last = $asks->first();
    $reopen = $last?->answered_at && in_array($last->decision, [null, ExtraAsk::ANSWERED], true) && ExtraAsk::holding($last->deal)?->id !== $last->id && auth()->user()?->canEditDeals();
@endphp
@if ($asks->isEmpty())
    <div {{ $attributes }}><x-mail.window-button :url="$compose" label="Сделать доп. просьбу" icon="mail" class="btn-s"/></div>
@else
    <section {{ $attributes }}>
        <div class="letters-head letters-head--acts !mb-0">
            <h2>Доп. просьбы</h2>
            <div class="letters-acts">
                <button type="button" class="letters-act" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $compose }}"><x-ui.icon name="add" class="size-4"/>Доп. просьба</button>
            </div>
        </div>
        <div class="list">
            @foreach ($asks as $ask)
                @php $letter = $ask->answer_message_id ?? $ask->message_id; @endphp
                @php $menu = $reopen && $loop->first; @endphp
                @if ($letter && ! $menu)
                    <button type="button" class="row w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/offers/{{ $n }}/letters?at={{ $letter }}">
                        <span class="min-w-0 flex-1"><span class="block">{{ \Illuminate\Support\Str::ucfirst($ask->phrase()) }}</span><span class="row-sub nums">{{ $ask->status() }}</span></span>
                        <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
                    </button>
                @else
                    <div class="row">
                        <span class="min-w-0 flex-1"><span class="block">{{ \Illuminate\Support\Str::ucfirst($ask->phrase()) }}</span><span class="row-sub nums">{{ $ask->status() }}</span></span>
                        @if ($menu)
                            <x-ui.more :id="'extra-more-'.$ask->id" label="Действия с просьбой" class="more-pill--bare">
                                <div class="menu-group">
                                    @if ($letter)
                                        <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/offers/{{ $n }}/letters?at={{ $letter }}"><x-ui.icon name="mail" class="size-4"/>{{ $ask->answer_message_id ? 'Ответ поставщика' : 'Письмо с просьбой' }}</button>
                                    @endif
                                    <form method="post" action="/offers/{{ $n }}/extra-asks/{{ $ask->id }}/reopen" class="contents">@csrf<button class="menu-item w-full" role="menuitem"><x-ui.icon name="undo" class="size-5"/>Вопрос не решён</button></form>
                                </div>
                            </x-ui.more>
                        @endif
                    </div>
                @endif
            @endforeach
        </div>
    </section>
@endif

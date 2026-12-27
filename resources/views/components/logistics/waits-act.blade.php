{{-- Машину забрали, а акт нам ещё не прислали (27.12.2026, `PickupLetters::waitsAct`): не дело, просто сказать. Акт пришёл с другим названием
     («WhatsApp Image…») — отправить или отметить можно отсюда же. --}}
@props(['offer'])
@php
    $trip = auth()->user()?->canEditDeals() ? \App\Logistics\PickupLetters::waitsAct($offer) : null;
    $url = $trip ? \App\Logistics\PickupLetters::url($offer, $trip, 'act') : null;
@endphp
@if ($trip)
    <div {{ $attributes }}>
        <p class="text-sm text-ink-muted">Ждём акт вывоза, забрали {{ \App\Support\Ago::day($trip->picked_at) }}</p>
        <div class="step-acts mt-2">
            @if ($url)<button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $url }}">Отправить акт…</button>@endif
            <form method="post" action="/offers/{{ $offer->number }}/pickup-letter-skip" data-turbo-confirm="Поставщику сообщили не письмом?" data-turbo-confirm-label="Сообщили сами">
                @csrf<input type="hidden" name="kind" value="act">
                <button class="btn btn-s btn-quiet">Сообщили сами</button>
            </form>
        </div>
    </div>
@endif

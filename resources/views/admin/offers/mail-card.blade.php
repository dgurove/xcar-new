{{-- Письма и доп. просьбы поставщику одним куском — страница машины (в карточке) и окно машины (разделом), 23.11.2026, владелец:
     «единые модули». Есть письма — `x-mail.letters` с «Написать / Ответить» словом в строке темы, просьбы — своим
     разделом над письмами с «+ Доп. просьба» (28.12.2026; просьб ещё не было — она у писем); писем нет — блок просьб с «Сделать доп. просьбу». Ждёт `$mailCard` (письма и почта CRM),
     `$extraRequest`, `$messages`, `$asks`, `$stages`, `$offer`, `$n`. Видно три свежих письма, остальные — «Ещё N писем»
     (23.11.2026, владелец: «сворачивать письма в сделке до трёх последних»). --}}
@if ($mailCard)
    {{-- «Ответить» и «Доп. просьба» — лаймовыми словами справа под темой писем (23.11.2026, владелец выбрал из макетов). --}}
    @php $hasAsks = $extraRequest && \App\Offers\ExtraAsk::where('offer_id', $offer->id)->exists(); @endphp
    <x-mail.letters :messages="$messages" :url="'/offers/'.$n.'/letters'" :asks="$asks" :stages="$stages" split :fold="3" :count="false">
        <x-slot:tools>
            @if ($extraRequest && ! $hasAsks)<button type="button" class="letters-act" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/work/mail/new?offer={{ $n }}&extra=1"><x-ui.icon name="add" class="size-4"/>Доп. просьба</button>@endif
        </x-slot:tools>
        @if ($hasAsks)
            <x-slot:above><x-offer.extra-request :offer="$offer"/></x-slot:above>
        @endif
    </x-mail.letters>
@elseif ($extraRequest)
    <x-offer.extra-request :offer="$offer"/>
@endif

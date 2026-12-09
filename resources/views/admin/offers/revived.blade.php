{{-- Вернулось из «Без подтверждений» письмом поставщика (18.11.2026, владелец: «кратко, компактно — чтобы понять, что произошло»)
     или заявкой на приём (09.12.2026, владелец: «с подписью, что была опубликована с такого-то по такое-то по такой-то цене»):
     «(!) Было опубликовано 24.11–27.11 за 3 540 000 ₽, подтверждений не было, заявка на приём 27.11 ›» — письмо окном писем на нём
     (`ReviveClosed`). Возвраты до 09.12.2026 без начала показа — «По цене …, приём закрыт …». --}}
@if ($revived = $offer->revival())
    @php
        $said = $revived['bids'] ? 'было '.$revived['bids'].' '.\App\Support\Plural::of($revived['bids'], ['подтверждение', 'подтверждения', 'подтверждений']) : 'подтверждений не было';
        $price = $revived['asking'] ? \App\Support\Money::rub($revived['asking']) : null;
        $cause = $revived['intake'] ? 'заявка на приём' : 'письмо';
        $causeAt = $revived['letter']?->date_at;
    @endphp
    {{-- В карточке «Цены» страницы промежутка между строками нет (в окне — `gap` блока): `spaced`. Одной строкой текста, а не
         столбиками `.detail-line`: переносится по словам, «не было,» не остаётся одно. --}}
    @if ($revived['shown_at'])
        {{-- Красный кружок с «!» насквозь (09.12.2026, владелец: «чтобы заметили»), «Было опубликовано» — его слова. --}}
        <p @class(['revived-line !mt-0 text-sm text-ink-muted', 'mb-3' => $spaced ?? false])>
            <svg viewBox="0 0 16 16" class="revived-mark" aria-hidden="true"><path fill="currentColor" fill-rule="evenodd" d="M8 0a8 8 0 1 1 0 16A8 8 0 0 1 8 0Zm-.95 3.4h1.9l-.32 5.9H7.37l-.32-5.9ZM8 10.5a1.15 1.15 0 1 1 0 2.3 1.15 1.15 0 0 1 0-2.3Z"/></svg>
            <span>Было опубликовано {!! \App\Support\Ago::html($revived['shown_at'], words: false) !!}@if ($revived['closed_at'])–{!! \App\Support\Ago::html($revived['closed_at'], words: false) !!}@endif{{ $price ? ' за '.$price : '' }}, {{ $said }}@if ($revived['letter'] || $revived['intake']),@endif
            @if ($revived['letter'])
                <button type="button" class="reprice-letter" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/offers/{{ $offer->number }}/letters?at={{ $revived['letter']->id }}">{{ $cause }} {!! \App\Support\Ago::html($causeAt, words: false) !!} ›</button>
            @elseif ($revived['intake'])
                заявка на приём {!! \App\Support\Ago::html($revived['intake_at'], words: false) !!}
            @endif
            </span>
        </p>
    @else
        <p @class(['detail-line !mt-0 text-sm text-ink-muted', 'mb-3' => $spaced ?? false])>
            <span>{{ $price ? 'По цене '.$price.' '.$said : mb_ucfirst($said) }}</span>
            @if ($revived['closed_at'])<span>приём закрыт {!! \App\Support\Ago::html($revived['closed_at'], words: false) !!}</span>@endif
            @if ($revived['letter'])
                <button type="button" class="reprice-letter" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/offers/{{ $offer->number }}/letters?at={{ $revived['letter']->id }}">письмо {!! \App\Support\Ago::html($causeAt, words: false) !!} ›</button>
            @endif
        </p>
    @endif
@endif

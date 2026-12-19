{{-- Метки оффера цветом — чипами; коробка, привод и НДС — строкой текста (год уже в названии) за ними
     (владелец 10.10.2026: «что-то чипами, что-то текстом»; коды и метки — чипы, факты — текст). extra — ещё куски
     этой строки («видят 4»). --}}
@props(['offer', 'facts' => true, 'vat' => true, 'extra' => []])
@php
    $style = fn (string $color) => \App\Offers\Tag::style($color);
    $text = array_values(array_filter([
        ...($facts ? [$offer->transmission?->label(), $offer->drive?->label()] : []),
        // Только «с НДС»: без НДС — почти всё, писать это везде незачем (владелец 11.10.2026).
        // Метка «С НДС» уже есть — второй раз словом не пишем (19.12.2026: «С НДС с НДС» под названием).
        $vat && $offer->prices_include_vat && ! collect($offer->tags ?? [])->contains(fn ($t) => mb_strtolower(trim($t)) === 'с ндс') ? 'с НДС' : null,
        ...$extra,
    ]));
@endphp
{{-- Покупателю меток нет: это условия сделки XCAR с менеджером («Оплата по счету», «Отсрочка оплаты», 13.10.2026). --}}
@foreach (auth()->user()?->isBuyer() ? [] : ($offer->tags ?? []) as $name)
    <span class="tag" style="{{ $style(\App\Offers\Tag::colorOf($name, $offer->tag_colors)) }}">{{ $name }}</span>
@endforeach
@if ($text)<span class="nums text-sm text-ink-muted">{{ implode(', ', $text) }}</span>@endif

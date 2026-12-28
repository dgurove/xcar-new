{{-- Метки оффера цветом — чипами; коробка и привод — строкой текста (год уже в названии) за ними
     (владелец 10.10.2026: «что-то чипами, что-то текстом»; коды и метки — чипы, факты — текст). extra — ещё куски
     этой строки («видят 4»). НДС — не здесь, а словом после суммы (`x-offer.price-vat`, 26.12.2026). --}}
@props(['offer', 'facts' => true, 'extra' => []])
@php
    $style = fn (string $color) => \App\Offers\Tag::style($color);
    $text = array_values(array_filter([
        ...($facts ? [$offer->transmission?->label(), $offer->drive?->label()] : []),
        ...$extra,
    ]));
@endphp
{{-- «Уценка» (28.12.2026, Андрей) — первой: жёлтая точка и слово обычным цветом; кому видна, решает `Offers\Markdown`. --}}
@if (\App\Offers\Markdown::shown($offer, auth()->user()))<span class="tag tag-markdown"><span class="card-tone card-tone--markdown"></span>Уценка</span>@endif
{{-- Покупателю меток нет: это условия сделки XCAR с менеджером («Оплата по счету», «Отсрочка оплаты», 13.10.2026). --}}
@foreach (auth()->user()?->isBuyer() ? [] : array_filter($offer->tags ?? [], fn ($t) => ! \App\Offers\Tag::isBuiltIn($t)) as $name)
    <span class="tag" style="{{ $style(\App\Offers\Tag::colorOf($name, $offer->tag_colors)) }}">{{ $name }}</span>
@endforeach
@if ($text)<span class="nums text-sm text-ink-muted">{{ implode(', ', $text) }}</span>@endif

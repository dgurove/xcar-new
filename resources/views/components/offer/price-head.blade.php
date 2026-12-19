{{-- Цена машины крупно: «497 000 → 640 000 ₽» (заявленная → продажи, `PriceView`), «с НДС» и заявленная строками ниже.
     Одна на окно машины сайта (`x-offer.deal-body`) и шаг «Цена для покупателя» шторки подтверждения (`x-offer.bid-choice`,
     12.11.2026). Слот `aside` — справа в строке цены (крестик листа). --}}
@props(['price', 'aside' => null, 'vat' => true])
@if ($price->shown())
    <div {{ $attributes }}>
        <div class="flex items-start gap-2">
            <div class="nums min-w-0 flex-1 text-[32px] font-semibold leading-tight" data-controller="fit" data-shape-slot="price">@if ($price->withFrom())<span class="text-ink-muted">{{ $price::money($price->from) }}&nbsp;→</span>&nbsp;@endif{{ $price::money($price->to) }}&nbsp;₽</div>
            {{ $aside }}
        </div>
        {{-- Обе суммы одним кеглем, заявленная бледнее (19.12.2026, владелец: «в заголовке цены разными размерами — странно»).
             «с НДС» — строкой под ценой, полужирным цветом текста (владелец: «очень важная информация»). --}}
        @if ($vat && $price->vat)<div class="mt-1 text-lg font-semibold">с НДС</div>@endif
        @if ($price->declared)<div class="mt-1 nums text-sm text-ink-muted">заявленная {{ $price::money($price->declared) }}</div>@endif
    </div>
@endif

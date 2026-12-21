{{-- НДС поставщика, который надо проверить человеку (21.12.2026, владелец по 1010580/2026: скан договора комиссии снял 22 % Андрея, счёт
     перевыставился молча; «доведи до ума, чтобы без косяков»). Строкой в «Счёте и договоре», как заготовка счёта (`x-deal.invoice-gaps`):
     — поставщик пишет «без НДС» поперёк выбора, а другое о машине говорит «с НДС» (`supplier_vat_ask`) — ставка осталась, решить;
     — письмо или документ перебили выбор человека сами (`supplier_vat_proof.was`) — проверить и «Вернуть» одним нажатием.
     Нажатие — шторка: откуда (файл или письмо), цитата, почему, две кнопки. Ответ — выбор человека (`SupplierVat::decide`). --}}
@props(['deal'])
@php
    use App\Billing\Vat;
    use App\Offers\SupplierVat;
    $offer = $deal->offer;
    $ask = $offer->supplier_vat_ask;
    $proof = in_array($offer->supplier_vat_source, ['letter', 'document'], true) ? $offer->supplier_vat_proof : null;
    $was = $proof['was'] ?? null;
    $show = $deal->isActive() && auth()->user()?->canEditDeals() && ($ask || $was);
    if ($show) {
        $now = (int) $offer->supplier_vat;
        $word = fn (int $r) => $r ? Vat::label($r) : 'без НДС';
        $src = $ask ?? $proof;
        $at = isset($src['at']) ? \Illuminate\Support\Carbon::parse($src['at']) : null;
        $kind = $ask['source'] ?? $offer->supplier_vat_source;
        $from = ($kind === 'letter' ? 'Письмо поставщика' : 'Документ поставщика').($at ? ' '.$at->format('d.m') : '');
        $title = $ask ? 'Поставщик пишет без НДС' : 'НДС сменился сам';
        $sub = $ask ? 'выбрано '.$word($now).', решить' : $word($was['rate']).' → '.$word($now).', проверить';
        // Кнопки: первая — что предлагает поставщик (ask) или вернуть прежнее (was), вторая — оставить как есть.
        $acts = $ask
            ? [[(int) $ask['rate'], 'ask', \Illuminate\Support\Str::ucfirst($word((int) $ask['rate']))], [$now, 'ask', 'Оставить '.$word($now)]]
            : [[(int) $was['rate'], 'restore', 'Вернуть '.$word((int) $was['rate'])], [$now, 'confirm', 'Верно, '.$word($now)]];
        $id = 'vat-check-'.$deal->id;
    }
@endphp
@if ($show)
    <div data-controller="sheet" class="contents">
        <button type="button" class="row w-full text-left" data-action="sheet#open" aria-controls="{{ $id }}">
            <x-ui.row-icon name="alert"/>
            <span class="min-w-0 flex-1">
                <span class="block truncate">{{ $title }}</span>
                <span class="row-sub"><span class="text-ink-muted">{{ $sub }}</span></span>
            </span>
            <x-ui.chevron/>
        </button>
        <x-ui.sheet :id="$id" title="НДС поставщика">
            <div class="flex flex-col gap-4">
                <div class="list">
                    @if (! empty($src['href']) && ! empty($src['file']))
                        <x-ui.file :name="$src['file']" :href="$src['href']" :size="$from"/>
                    @elseif (! empty($src['letter']))
                        <button type="button" class="row w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $src['letter'] }}">
                            <x-ui.row-icon name="mail"/>
                            <span class="min-w-0 flex-1"><span class="block truncate">{{ $src['subject'] ?: 'Письмо поставщика' }}</span><span class="row-sub text-ink-muted">{{ $from }}</span></span>
                            <x-ui.chevron/>
                        </button>
                    @else
                        <div class="row">{{ $from }}</div>
                    @endif
                </div>
                @if (! empty($src['quote']))<p class="px-1">«{{ trim($src['quote'], '…') }}»</p>@endif
                @if ($ask)
                    <p class="px-1 text-sm text-ink-muted">{{ $ask['why'] }}. Ставку не меняли</p>
                @else
                    <p class="px-1 text-sm text-ink-muted">Было {{ $word($was['rate']) }}, выбирал {{ $was['who'] }}</p>
                @endif
                <div class="flex flex-col gap-2">
                    @foreach ($acts as [$rate, $why, $label])
                        <form method="post" action="/work/deals/{{ $deal->id }}/supplier-vat">
                            @csrf
                            <input type="hidden" name="rate" value="{{ $rate }}">
                            <input type="hidden" name="why" value="{{ $why }}">
                            <button class="btn btn-quiet btn-block">{{ $label }}</button>
                        </form>
                    @endforeach
                </div>
            </div>
        </x-ui.sheet>
    </div>
@endif

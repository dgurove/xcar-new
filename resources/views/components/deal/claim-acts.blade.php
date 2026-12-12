{{-- Ответ на заявку менеджера об оплате: «Поступила», «Не поступила» (шторка причины), «Это за другое», документ об оплате за него (из `admin/deals/money-bill`,
     04.12.2026 — ещё шторка «Деньги сделки», `x-deal.money-lock`, и шаг оплаты `x-route.path`). `prefix` — своё имя шторкам, когда та же
     заявка уже стоит на странице (шторка «Деньги сделки» поверх «Продажи» или шага): одинаковые id открывались стопкой и путали морф. --}}
@props(['payment', 'prefix' => ''])
@php
    use App\Support\Money;
    $p = $payment;
    $other = \App\Billing\Actions\SwapPaymentProof::supplierTarget($p);
    // Документ об оплате за менеджера — кнопкой, пока его нет; есть — «Приложить ещё» в «⋯» его строки (`x-deal.slip-row`).
    $attach = ! $p->slip() && auth()->user()?->canEditDeals() && \App\Billing\Actions\AttachPaymentSlip::open($p);
    // «Поступила / Не поступила» у подбора — только принимающему оплату подбора (08.12.2026, `FeeTakers`).
    $checks = $p->staffChecks() && \App\Billing\FeeTakers::may(auth()->user(), $p->invoice);
@endphp
{{-- По чеку деньги ушли не продавцу счёта (`SlipPayee`, 12.12.2026) — серой строкой над «Поступила», сотрудникам: это бывает и
     нормой, не тревога (владелец: «зачем такие скримеры»); своей строкой во всю ширину, с переносом (`.money-acts` — `nowrap`). --}}
@if ($p->payee_alert && auth()->user()?->canEditDeals())<p class="w-full whitespace-normal text-sm text-ink-muted">{{ $p->payee_alert }}</p>@endif
{{-- Ни проверить, ни перенести нечего — ничего: пустой ряд кнопок оставлял дыру под строкой заявки. --}}
@if ($checks || $other || $attach)
<div {{ $attributes->class('claim-acts') }}>
    {{-- Проверяем не мы (ПРАЙМ — выписка) или нет документа об оплате у Р.О.С. — без «Поступила» и «Не поступила» (`Payment::staffChecks`,
         04.12.2026, владелец); что ждём — словом в строке заявки (`x-money.payment`). --}}
    @if ($checks)
    <form method="post" action="/work/payments/{{ $p->id }}/confirm" class="contents" data-turbo-confirm="Поступила {{ Money::rub($p->amount) }}?">@csrf<x-ui.button size="sm">Поступила</x-ui.button></form>
    <div data-controller="sheet" class="contents">
        <button type="button" class="btn btn-s btn-quiet" data-action="sheet#open">Не поступила</button>
        <x-ui.sheet :id="$prefix.'reject-bill-'.$p->id" title="Оплата не поступила">
            <form method="post" action="/work/payments/{{ $p->id }}/reject" class="flex flex-col gap-3">@csrf<x-ui.field name="reason" label="Что не так" placeholder="Денег на счёте нет, документ об оплате не читается"/><x-ui.sheet-foot variant="secondary">Не поступила</x-ui.sheet-foot></form>
        </x-ui.sheet>
    </div>
    @endif
    <x-deal.claim-other :payment="$p" :prefix="$prefix"/>
    {{-- Документ об оплате за менеджера (04.12.2026): «Приложить за менеджера», серой. --}}
    @if ($attach)<x-deal.slip-attach :invoice="$p->invoice" :payment="$p" :prefix="$prefix"/>@endif
</div>
@endif

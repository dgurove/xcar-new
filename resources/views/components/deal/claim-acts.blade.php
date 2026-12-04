{{-- Ответ на заявку менеджера об оплате: «Поступила», «Не поступила» (шторка причины), «Это за другое» (из `admin/deals/money-bill`,
     04.12.2026 — ещё шторка «Деньги сделки», `x-deal.money-lock`, и шаг оплаты `x-route.path`). `prefix` — своё имя шторкам, когда та же
     заявка уже стоит на странице (шторка «Деньги сделки» поверх «Продажи» или шага): одинаковые id открывались стопкой и путали морф. --}}
@props(['payment', 'prefix' => ''])
@php use App\Support\Money; $p = $payment; @endphp
<div {{ $attributes->class('claim-acts') }}>
    <form method="post" action="/work/payments/{{ $p->id }}/confirm" class="contents" data-turbo-confirm="Поступила {{ Money::rub($p->amount) }}?">@csrf<x-ui.button size="sm">Поступила</x-ui.button></form>
    <div data-controller="sheet" class="contents">
        <button type="button" class="btn btn-s btn-quiet" data-action="sheet#open">Не поступила</button>
        <x-ui.sheet :id="$prefix.'reject-bill-'.$p->id" title="Оплата не поступила">
            <form method="post" action="/work/payments/{{ $p->id }}/reject" class="flex flex-col gap-3">@csrf<x-ui.field name="reason" label="Что не так" placeholder="Денег на счёте нет, документ об оплате не читается"/><x-ui.sheet-foot variant="secondary">Не поступила</x-ui.sheet-foot></form>
        </x-ui.sheet>
    </div>
    <x-deal.claim-other :payment="$p" :prefix="$prefix"/>
</div>

{{-- Договор, который ещё не готов, — строкой, как будто готов (18.11.2026, владелец: «договор так же», как счёт, только без
     «Сформировать без прописки»): без второй строки (с 22.11.2026). Под строкой — «Приложить подписанный» (подписали вне системы).
     Нажатие — шторка «Заполнить договор» (`x-deal.contract-fill`, 04.12.2026). --}}
@props(['deal', 'attach' => false, 'note' => null, 'noteTone' => 'muted'])
@php
    $contract = \App\Offers\DealContract::for($deal);
    // Шаблон с прочерками — скачать и заполнить руками (23.11.2026, владелец: «мало ли что бывает»): Word / PDF у строки, «Заполнить…»
    // под ней — та же шторка, что у готового (`x-deal.contract-fill-sheet`). «Отправить как есть» здесь нет: с прочерками не шлём.
    $base = '/work/deals/'.$deal->id;
    $name = preg_replace('/\.pdf$/', '', (new \App\Offers\DkpDocument($contract))->fileName());
    $canFill = $attach && $deal->buyer_id && auth()->user()?->canEditDeals() && \App\Offers\Actions\EditContract::allows($deal);
    $canAttach = $attach && \App\Offers\Actions\AttachSignedContract::allows($deal);
    $fill = 'contract-edit-'.$deal->id;
@endphp
<div class="contents">
    <div class="row">
        <button type="button" class="flex min-w-0 flex-1 items-center gap-3 text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="deal-contract-gaps-{{ $deal->id }}:open">
            <x-ui.file-icon name="dkp.pdf"/>
            {{-- Чего нет — не подписью (22.11.2026, владелец: «покупатель, продавец и ПТС уже рядом написаны — подпись не нужна»):
                 строками «Владелец», «ПТС», «Покупатель» рядом, словом «нужны данные» над блоком и списком в шторке. --}}
            {{-- «наш, черновик» второй строкой всегда (11.12.2026, владелец про AUT-26-1153557: «я не понял, что это, он что-то приложил или это
                 наше?»; выбрал вариант А): собирает система по данным сделки, с прочерками, пока чего-то нет. --}}
            <span class="min-w-0 flex-1"><span class="block truncate">Договор купли-продажи</span><span class="row-sub">наш, черновик@if ($note), <span class="step-check-state--{{ $noteTone }}">{{ $note }}</span>@endif</span></span>
        </button>
        @if ($attach)<x-deal.dkp-download :deal="$deal" :base="$base" :name="$name"/>@endif
    </div>
    {{-- Подписали вне системы — кнопкой словами под строкой, как у готового договора (`x-deal.contract-doc`; 22.11.2026, владелец:
         «где прикрепление подписанного договора» — тут стояла скрепка справа в строке). --}}
    {{-- Как у готового: «Заполнить…» строкой, под ней «Приложить подписанный» во всю ширину (парой на телефоне не влезали). --}}
    @if ($canFill)
        <div class="send-under"><button type="button" class="btn btn-quiet btn-s w-full gap-2" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $fill }}:open"><x-ui.icon name="edit" class="size-4"/>Заполнить…</button></div>
    @endif
    @if ($canAttach)
        <div class="send-under"><x-deal.attach-signed :deal="$deal" :base="$base" wide/></div>
    @endif
    @if ($canFill)<x-deal.contract-fill-sheet :id="$fill" :base="$base" :name="$name"/>@endif
    @if (\App\Offers\ContractFill::once($deal))<x-deal.contract-fill :deal="$deal"/>@endif
</div>

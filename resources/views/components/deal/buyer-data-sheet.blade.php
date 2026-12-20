{{-- Шторка «Данные покупателя» / «Данные для договора» (`x-deal.buyer`) своим куском (20.12.2026): на странице и в окне машины она
     догружается фоном (`App\Offers\DeferredSheets`, рецепт `deal.buyer-data`), остальное — как было. Что решает строка покупателя
     (`ready`, `for`, `change`), приходит от неё же: правило одно. `lead` — кнопка проверки реквизитов этой сделки уже стоит в шаге
     (`x-deal.buyer-check` помнит это в запросе): у отложенной шторки запрос другой, отметку несёт рецепт. --}}
@props(['deal', 'key' => '', 'ready' => false, 'for' => 'договора', 'change' => false, 'open' => false, 'lead' => false])
@php
    $shownLead = request()->attributes->get('buyer-check-lead', []);
    if ($lead) {
        $shownLead[$deal->id] = true;
    } else {
        unset($shownLead[$deal->id]);
    }
    request()->attributes->set('buyer-check-lead', $shownLead);
    $buyer = \App\Offers\DealContract::for($deal)->loadMissing(['buyer.party'])->buyer;
    $dataSheet = 'deal-buyer-data-'.$deal->id.$key;
    $chooseSheet = 'deal-buyer-choose-'.$deal->id.$key;
    $scanPdf = $buyer?->party?->needsPassportScan() && $buyer->party->getMedia('passport')->isNotEmpty()
        ? ['url' => '/parties/'.$buyer->party->id.'/passport.pdf', 'type' => 'pdf', 'name' => \App\Billing\Documents\PassportPdf::fileName($buyer->party), 'label' => 'Паспорт'] : null;
@endphp
<x-ui.sheet :id="$dataSheet" :title="$ready ? 'Данные покупателя' : 'Данные для '.$for" :open="$open" tall>
    @php $buyerParty = $buyer->party ?? \App\Billing\Party::forUser($buyer); @endphp
    {{-- Карточка организации файлами — в самих полях (`x-billing.card-files` в `buyer-fields`, 27.11.2026). --}}
    <form method="post" action="/work/deals/{{ $deal->id }}/contract" class="flex flex-col gap-3" id="{{ $dataSheet }}-form">
        @csrf @method('put')
        {{-- Вид у заведённого — только физлицо или ИП того же человека; организация — другой покупатель (26.11.2026). --}}
        <x-billing.buyer-fields :party="$buyerParty" :key="'crm-buyer-'.$deal->id.$key" :scan="$dataSheet.'-form'" :fallback="$buyer->name" :kinds="$buyer->isBuyerDraft() ? null : $buyerParty->sameKinds()" phone>
            {{-- Скан одним PDF — под плитками скана, а не над видом покупателя (06.11.2026). --}}
            @if ($scanPdf)
                <x-slot:scan-after>
                    <div class="list mt-3">
                        <x-ui.doc :doc="$scanPdf" class="row">
                            <x-ui.file-icon name="skan.pdf"/>
                            <span class="min-w-0 flex-1">Скан паспорта</span>
                            <x-ui.chevron/>
                        </x-ui.doc>
                    </div>
                </x-slot:scan-after>
            @endif
        </x-billing.buyer-fields>
        <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
    </form>
    {{-- «Отправить реквизиты» поставщику (30.11.2026, владелец: «всегда иметь кнопку в меню „Данные покупателя“») — письмо
         шаблоном реквизитов (`Deal::requisitesLetterUrl`); не проверены — сначала проверка (`x-deal.buyer-check`). --}}
    @if (($buyerParty->readyForInvoice() || $buyerParty->readyForContract()) && auth()->user()?->canEditDeals() && ($reqUrl = $deal->requisitesLetterUrl()))
        @if ($deal->contract?->needsBuyerCheck())
            <div class="mt-3"><x-deal.buyer-check :deal="$deal" then="requisites" label="Отправить реквизиты" class="w-full"/></div>
        @elseif (\App\Offers\Actions\ChooseRequisites::offers($deal))
            {{-- Реквизиты покупателя у поставщика, где выбирают «Р.О.С. или покупатель» (12.12.2026, `ChooseRequisites`): отсюда — это
                 выбор покупателя, схема «Напрямую» железно, потом окно письма. --}}
            <form method="post" action="/work/deals/{{ $deal->id }}/requisites">
                @csrf
                <input type="hidden" name="who" value="buyer">
                <input type="hidden" name="letters" value="{{ $reqUrl }}">
                <button class="btn btn-accent btn-s mt-3 w-full gap-2"><x-ui.icon name="send" class="size-4"/>Отправить реквизиты поставщику</button>
            </form>
        @else
            <button type="button" class="btn btn-accent btn-s mt-3 w-full gap-2" data-controller="emit" data-action="sheet#close emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $reqUrl }}"><x-ui.icon name="send" class="size-4"/>Отправить реквизиты поставщику</button>
        @endif
    @endif
    @if ($change)
        <button type="button" class="btn btn-quiet btn-s mt-3 w-full" data-controller="emit" data-action="sheet#close emit#send" data-emit-event-param="{{ $chooseSheet }}:open">Другой покупатель</button>
    @endif
</x-ui.sheet>

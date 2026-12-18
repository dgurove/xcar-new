{{-- Платёжка поставщику строкой блока «Поставщику» (16.11.2026): пока шаг оплаты ждёт документ — «Платёжка — Приложить ›» (шторка
     `x-deal.payment-proof-sheet`, та же, что в шаге; приложили — «Оплата приложена, шаг пройден»); после — файлом PDF для поставщика
     с тем, что дальше («ждём подтверждения», «оплачено»). Ждёт из `supplier-rows`: $deal, $proofOpen, $proofReq, $proofFiles,
     $proofSent, $proofState. --}}
@if ($proofOpen)
    {{-- Строкой «Платёжка — Приложить»: нажатие — выбор фото и файлов телефоном, дальше шторка «Приложить» (24.11.2026). --}}
    <x-deal.payment-proof-sheet :id="'payment-proof-card-'.$deal->id" :deal="$deal" :requirement="$proofReq" button="row sale-row signed-add">
        <x-slot:trigger>
            <span class="sale-row-label">Документ об оплате</span><span @class(['sale-row-value', 'text-accent-text' => $proofFiles->isEmpty()])>{{ $proofFiles->isEmpty() ? 'Приложить' : 'приложена, '.$proofFiles->count() }}</span><x-ui.icon name="attach" class="size-5 shrink-0 text-ink-dim"/>
        </x-slot:trigger>
    </x-deal.payment-proof-sheet>
@elseif ($proofSent)
    <x-deal.doc-row :href="'/work/deals/'.$deal->id.'/payment-proof.pdf'" title="Документ об оплате" :name="\App\Offers\Documents\PaymentProofPdf::fileName($deal)">
        @if ($proofState)<span @class(['text-open' => str_starts_with($proofState, 'оплачено')])>{{ $proofState }}</span>@endif
    </x-deal.doc-row>
    {{-- Новый документ после пройденного шага (18.12.2026, `AddPaymentProof`): строкой под общим PDF, «Отправить поставщику» — письмо
         ответом в его ветку только с ним (`Template::newProof`, `proof`); ушло — «ушёл поставщику». «Попросить новый документ» —
         менеджеру в чат с «Приложить» (`AskPaymentProof`), пока ждём — строкой «ждём от менеджера». --}}
    @php
        $proofStaff = (bool) auth()->user()?->canEditDeals();
        $proofLate = \App\Offers\Documents\PaymentProofPdf::late($deal);
        $proofAskable = $proofStaff && $deal->paidProof();
        $proofAsked = $proofAskable ? \App\Chats\Needs::open($deal, \App\Chats\Needs::PROOF) : null;
        $proofTpl = $proofStaff && $proofLate->isNotEmpty() ? \App\Mail\Template::newProof()->id : null;
    @endphp
    @foreach ($proofLate as $m)
        @php $proofSentAt = $m->getCustomProperty('supplier_sent_at'); @endphp
        <x-ui.file class="row" :name="\App\Media\DocName::of($m)" :href="'/files/'.$m->id" :mime="$m->mime_type" :bytes="$m->size"
            :size="$proofSentAt ? null : \App\Support\Ago::at($m->created_at, true, words: false)"
            :note="$proofSentAt ? 'ушёл поставщику '.\App\Support\Ago::day(\Illuminate\Support\Carbon::parse($proofSentAt)) : null"/>
        @if ($proofTpl && ! $proofSentAt)
            <div class="send-under">
                <button type="button" class="btn btn-accent btn-s gap-2" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open"
                    data-emit-url-param="/work/mail/new?offer={{ $deal->offer->number }}&template={{ $proofTpl }}&proof={{ $m->id }}"><x-ui.icon name="send" class="size-4"/>Отправить поставщику</button>
            </div>
        @endif
    @endforeach
    @if ($proofAskable)
        <div class="contents" data-controller="sheet">
            <button type="button" class="row sale-row" data-action="sheet#open" aria-controls="proof-ask-{{ $deal->id }}">
                <span class="sale-row-label">{{ $proofAsked ? 'Новый документ об оплате' : 'Попросить новый документ' }}</span>
                @if ($proofAsked)<span class="sale-row-value">ждём от менеджера</span>@endif
                <x-ui.chevron/>
            </button>
            <x-deal.proof-ask-sheet :id="'proof-ask-'.$deal->id" :deal="$deal" :asked="$proofAsked"/>
        </div>
    @endif
@endif

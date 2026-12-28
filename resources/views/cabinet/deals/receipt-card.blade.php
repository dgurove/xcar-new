{{-- Деньги и документы сделки менеджеру — ОДИН блок у всех схем и на всех шагах (18.11.2026, владелец: «надо везде блок нормальный
     с суммами, счётом, договором, покупателем и ссылкой на оплату подбора»; «всегда СНАЧАЛА счёт, потом договор, и лежать они
     должны ВМЕСТЕ»; «по ссылке за машину НИКОГДА не платят — только по счёту или наличными; по ссылке только подбор»). Стоит
     сразу под шагом (`cabinet.deals.show`, гараж — `garage.cars.show`); чек-листа договора, карточек «Договор и счёт»,
     «Договор уже подписан?», «Укажите покупателя» и денег справа больше нет — всё здесь, порядком CRM («Продажа»):
     сумма сделки → «К оплате» (ТС и услуги подбора строками, способ, счёт, ссылка и документы — в шторке строки, `x-deal.pay-row`) →
     покупатель и договор → вознаграждение, каждое своей карточкой (27.12.2026, владелец: две карточки со способами — «дикое месиво»,
     выбрал вариант Б, `notes/mockups/pay-cards-2026-12-27.html`).
     Вход: $deal, $offer, $invoices, $requirement, $position. --}}
@php
    use App\Support\Money;
    use App\Billing\ChargeKind;
    use App\Billing\InvoiceState;
    use App\Offers\DealScheme;
    $me = auth()->user();
    $mine = $deal->buyer_id === $me->id;
    $live = $deal->isLive();
    $scheme = $deal->schemeOf();
    $ours = in_array($scheme, [DealScheme::Prime, DealScheme::Ros], true);
    $direct = $deal->paysSelection();
    // Менеджер сам платит поставщику по его счёту — и «страховой напрямую», и гаражная «платит менеджер» (20.11.2026, владелец по
    // 7925/046/01102/26: «гараж — та же сделка с доп. этапом и расходами, всё остальное ровно то же»; гаражной `paysSelection` нет —
    // подбор у неё долей, — и счёт Альфы со своей платёжкой у Сергея не показывались, сумма поставщику — «уточним»).
    $toSupplier = $deal->paysSupplierSelf();
    $alive = $invoices->reject(fn ($i) => $i->state === InvoiceState::Void);
    $sale = $alive->first(fn ($i) => $i->kind === ChargeKind::Sale && $i->isShownToManager());
    $selection = $alive->first(fn ($i) => $i->kind === ChargeKind::Selection);
    $contract = \App\Offers\DealContract::for($deal)->loadMissing(['buyer.party']);
    $cb = $contract->buyer;
    $cbReady = (bool) $cb?->party?->readyAsBuyer();
    // Покупатель — сразу с открытия сделки (24.11.2026, владелец: «не после „Беру в работу“, а изначально, как только подтверждение
    // приняли»; до того — с согласия, `Deal::buyerOpen`). Спрашивать о нём (уведомления, «ваш ход») по-прежнему с согласия.
    // Покупателя выбирают и после закрытия сделки, пока машина покупателя с гаражом продаётся (`Deal::holderEditable`).
    $picking = $deal->holderEditable();
    // Прямая сделка (ДКП): наш договор — пустой бланк (`DealContract::blank`), покупатель для него не нужен, но внести его можно
    // (18.12.2026, менеджер: «почему там нельзя паспорт загрузить того, на кого договор будет?»; владелец: «покупатель по желанию»):
    // пока его нет — строка «Покупатель, не обязательно», нажатие — тот же выбор шторкой; просьб, задач и «ваш ход» нет (`needsBuyer`).
    // Договор уже подписан — вносить некого.
    $optionalBuyer = $picking && $deal->isDkp() && ! $deal->needsBuyer() && ! $deal->contractSigned() && \App\Offers\Documents\SignedContractPdf::files($deal)->isEmpty();
    $buyerShown = $cb || $optionalBuyer || ($picking && (($deal->hasContract() && ! $deal->isDkp()) || $deal->needsBuyer()));
    $pickHere = $picking && $mine && ! $me->isSuperBuyer() && (! $cb || $cb->isBuyerDraft());
    $left = fn ($i) => $i ? round($i->remaining() - $i->claimed(), 2) : 0;
    $payable = fn ($i) => $i && $mine && $i->state === InvoiceState::Issued && $left($i) > 0;
    // Состояние счёта словом справа от строки «кому» (сумма — числом рядом): оплачено, осталось, ждём подтверждения.
    $stateOf = function ($i) {
        if (! $i) return null;
        return match (true) {
            $i->state === InvoiceState::Paid => ['оплачено '.\App\Support\Ago::day($i->paid_at ?? $i->updated_at), 'text-open'],
            $i->claimed() > 0 && round($i->remaining() - $i->claimed(), 2) <= 0 => ['ждём подтверждения', 'text-ink-muted'],
            $i->remaining() < $i->total => ['осталось '.Money::rub($i->remaining()), 'text-ink-muted'],
            default => null,
        };
    };
    $nums = fn (float $v) => Money::nums($v, fmod($v, 1) ? 2 : 0);
    $signedFiles = \App\Offers\Documents\SignedContractPdf::files($deal);
    // Альфа (ПРАЙМ / Р.О.С.): договор — после подтверждённой оплаты, до неё строки договора нет.
    $contractRow = $deal->hasContract() && ! $deal->contractAfterPay();
    // Платёж поставщику на его шаге (Альфа «напрямую»): платёжка — ответ шага, закрывает его сама.
    $supplierStep = $live && $requirement && $toSupplier && $deal->paysSupplierOn($requirement->stage);
    $supplierFiles = $toSupplier ? \App\Offers\SupplierInvoice::shown($offer) : collect();
    // До какого дня ждёт поставщик — из его письма со счётом (22.12.2026, VW Polo 0328/046/01192/26), пока не оплачено.
    $supplierUntil = $supplierStep ? \App\Offers\SupplierInvoice::payUntil($deal) : null;
    // Шаг оплаты пройден документом — его листы строками, пока сделка идёт, и после подтверждения поставщиком тоже: поставщик бывает
    // просит новый документ (18.12.2026, Freelander 0810/046/01208/25), «Приложить ещё» — `AddPaymentProof`.
    $paidProof = $toSupplier && $mine ? $deal->paidProof() : null;
    // Сотрудник попросил новый документ (`AskPaymentProof`) — что просили серой фразой и лаймовая кнопка, пока не приложил.
    $proofAsk = $paidProof ? \App\Chats\Needs::open($deal, \App\Chats\Needs::PROOF) : null;
    $proofs = $toSupplier ? (($paidProof ?? $deal->sentPaymentProof())?->getMedia('files') ?? collect()) : collect();
    // На шаге оплаты поставщику уже приложенные, но ещё не ответившие шаг листы — тоже платёжками.
    $stepProofs = $supplierStep ? $requirement->getMedia('files') : collect();
    // Город подписания (25.11.2026, вариант А): на шаге оплаты, когда впереди запись на подписание, — «1 Где будет подписание?»
    // над кнопкой документа об оплате, «2 Документ об оплате»; пока города нет — кнопка серая (`Deal::needsSigningCity`, сервер тоже).
    $payStage = $live ? $offer->position(\App\Workflow\Track::Sale)?->stage : null;
    $cityHere = $payStage && $payStage->isPayStep() && ! \App\Billing\FeeGate::isStep($payStage) && ! $deal->contractSigned() && \App\Offers\Signing::routeBooks($payStage);
    $cityGap = $cityHere && $deal->needsSigningCity($payStage);
    // Сообщил об оплате, проверяем мы (07.12.2026, владелец выбрал вариант Б; `Offers\PaymentCheck`): счёт — «проверяем», документ —
    // строкой оплаты; ни города чипами, ни «Приложить ещё», ни «Наличными…»; город — строкой под счётом.
    $checking = $live && $mine && $payStage?->isPayStep() && \App\Offers\PaymentCheck::waiting()->has($deal->offer_id);
    // Единый счёт ПРАЙМ (07.12.2026, владелец: «мы ввели вознаграждение, выставили счёт — и уже тогда видят стоимость ТС, это цена ТС +
    // услуги подбора»; `Deal::hidesCost`): число — только по счёту, до него «уточним».
    $blindCar = $ours && ! $deal->forGarageBuyer() && $deal->hidesCost();
    $carSum = $blindCar && ! $sale ? null : ($ours ? ($sale ? $sale->total : \App\Offers\DealContract::priceFor($deal)) : ($deal->isDirect() && $deal->owner_price === null ? null : ($toSupplier ? $deal->supplierPayment() : $deal->ownerPrice())));
    $carState = $ours ? $stateOf($sale) : ($deal->prepaid_at ? ['оплачено', 'text-open'] : ($proofs->isNotEmpty() ? ['ждём подтверждения', 'text-ink-muted'] : null));
    $salePayments = $sale && $sale->relationLoaded('allPayments') ? $sale->allPayments->reject(fn ($p) => $p->source === \App\Billing\PaymentSource::Offset) : ($sale?->allPayments()->get()->reject(fn ($p) => $p->source === \App\Billing\PaymentSource::Offset) ?? collect());
@endphp
<div class="deal-money" id="money">
        {{-- У покупателя с гаражом цена продажи и есть сумма «ООО «ПРАЙМ»» ниже (26.11.2026) — второй раз её не пишем. --}}
        {{-- Сумма сделки — без вознаграждения сверху (04.12.2026, `Deal::salePrice`). --}}
        @php
            $sumShown = $deal->amount !== null && ! $deal->forGarageBuyer();
            $offsetShown = $direct && $deal->offset() && ! $deal->isDirect();
        @endphp

        {{-- «К оплате»: ТС и услуги подбора строками, каждая оплата целиком в своей шторке (27.12.2026, вариант Б, `x-deal.pay-row`). --}}
        @php
            $payTo = '/account/money/deals/'.$deal->id.'/pay';
            $oldPay = fn ($i) => $i && $errors->any() && old('invoice') == $i->id ? old('way') : null;
            // Счёт нашего юрлица: к оплате, проверяем оплату, оплачен.
            $carPay = ! $checking && $ours && $sale && $mine && $sale->state === InvoiceState::Issued && $sale->remaining() > 0;
            $saleWord = $ours && ($sale || $cb) ? ($checking && $sale ? ['проверяем оплату', 'muted'] : \App\Billing\DocWord::manager($sale, $cbReady)) : null;
            // Чьи данные нужны — словом: рядом не видно, что речь о покупателе (28.12.2026).
            $saleWord = $saleWord && $saleWord[0] === 'нужны данные' ? ['нужны данные покупателя', $saleWord[1]] : $saleWord;
            // «Ещё» — только когда документ об оплате уже приложен: полученные наличные или перевод без документа — «Приложить документ» (27.12.2026).
            $slipMore = $sale && $salePayments->contains(fn ($p) => $p->slip() !== null);
            $saleNo = $sale ? (str_starts_with($sale->label(), '№') ? $sale->label() : '№ '.$sale->label()) : null;
            $carOwes = $carPay && $left($sale) > 0;
            $carDone = $ours ? $sale?->state === InvoiceState::Paid : (bool) $deal->prepaid_at;
            $supplierDocs = ! $ours && ($supplierFiles->isNotEmpty() || $proofs->isNotEmpty() || $stepProofs->isNotEmpty() || $supplierStep);
            $carWays = match (true) {
                // Пока не выбран город подписания, платят только по счёту: город спрашиваем перед документом об оплате.
                $ours => array_filter(['bill' => 'По счёту', 'cash' => $carOwes && ! $cityGap ? 'Наличными' : null]),
                $scheme === DealScheme::Insurer || $toSupplier => ['bill' => 'По счёту поставщика'],
                default => ['bill' => 'Собственнику'],
            };
            $carUntil = $carOwes ? $sale->due_at : $supplierUntil;
            $feePay = $payable($selection);
            $feePayments = $selection ? $selection->allPayments()->get()->reject(fn ($p) => $p->source === \App\Billing\PaymentSource::Offset) : collect();
            $feeDone = $selection?->state === InvoiceState::Paid;
            // Закрытая сделка: строка без суммы не нужна; у покупателя с гаражом платят и после закрытия
            // (`holderEditable`). Открыть нечего — подписью чего ждать.
            $due = $live || $picking;
            $carShown = $due || $carSum !== null || $sale || $supplierDocs;
            $feeShown = ($direct || $selection) && ($due || $selection || (! $deal->rewardPending() && $deal->ours() > 0));
            $carWait = match (true) {
                ! $due => '',
                $toSupplier, $scheme === DealScheme::Insurer => 'ждём счёт поставщика',
                $ours => 'счёт не выставлен',
                default => 'собственнику',
            };
            $feeId = $selection ? 'pay-fee-'.$selection->id : 'pay-fee';
            $carId = 'pay-car-'.$deal->id;
            $asked = fn ($i) => $i && (int) request('invoice') === $i->id;
            $carOpen = $oldPay($sale) !== null || $errors->has('settlement_id') || session('open-pay') === 'car' || ($carPay && (request()->boolean('pay') || $asked($sale)));
            $feeLink = $feePay ? $selection->openLink() : null;
            $feeOpen = $feePay && ($oldPay($selection) !== null || (int) old('fee_contract') === $selection->id || session('open-pay') === 'fee' || ($feeLink && session('open-link') === $feeLink->id)
                || $asked($selection) || (! $carPay && request()->boolean('pay')));
            $cityTo = ['action' => '/deals/'.$deal->id.'/signing-city', 'search' => '/deals/'.$deal->id.'/signing-city/places'];
        @endphp
        <div class="box">
            {{-- Сумма сделки и что к оплате — одной карточкой (27.12.2026, владелец: «логичнее эти два блока объединить»). --}}
            @if ($sumShown || $offsetShown)
                <div class="deal-sum">
                    @if ($sumShown)<div><span class="pay-line-title">Сумма сделки</span><span class="pay-line-sum nums">{{ Money::rub($deal->salePrice()) }}</span></div>@endif
                    @if ($offsetShown)<div><span class="text-ink-muted">Взаимозачёт со страховой</span><span class="nums shrink-0 text-ink-muted">−{{ Money::rub($deal->offset()) }}</span></div>@endif
                </div>
            @endif
            @if ($carShown || $feeShown)
            <div class="list">
                @if ($carShown)
                <x-deal.pay-row :id="$carId" name="ТС" title="Оплата ТС" :wait="$carWait" :ways="$carWays" :until="$carUntil" :late="$carUntil && $carUntil->isBefore(today())" :done="$carDone" :open="$carOpen"
                    :left="$carSum === null ? null : (float) ($ours && $sale ? ($left($sale) > 0 ? $left($sale) : ($carDone ? $sale->total : $sale->remaining())) : $carSum)"
                    :total="$carSum === null ? null : (float) $carSum" :way="$oldPay($sale) === 'cash' ? 'cash' : 'bill'" :paid="$ours && $sale ? (float) $sale->paid : 0"
                    :state="$carOwes ? null : ($ours ? ($carDone ? 'оплачено' : ($saleWord[0] ?? null)) : ($carState[0] ?? null))">
                    <x-slot:bill>
                        @if ($ours && $sale)
                            @if ($carPay && $cityGap)
                                <x-deal.signing-city :deal="$deal" pay :action="$cityTo['action']" :search="$cityTo['search']"/>
                            @endif
                            <div class="list">
                                <x-deal.doc-row :href="'/account/invoices/'.$sale->id.'/pdf'.$sale->pdfStamp()" :title="'Счёт '.$saleNo" name="schet.pdf"><span>{{ $sale->seller?->config()['name'] }}</span></x-deal.doc-row>
                                @if ($cityHere && ! $cityGap)
                                    <x-deal.signing-city :deal="$deal" pay :action="$cityTo['action']" :search="$cityTo['search']"/>
                                @endif
                            </div>
                            @if ($carPay && $cityGap)
                                <div class="sheet-foot"><x-ui.attach label="Приложить документ об оплате" disabled/></div>
                            @elseif ($carPay)
                                {{-- «Приложить» одним документом (24.11.2026, `x-ui.photo-pdf`): фото и файлы — одно платёжное поручение
                                     чеком «я оплатил» на сумму поля (`MoneyController::payDoc`). --}}
                                <div class="sheet-foot">
                                    <x-deal.pay-doc :id="'slip-'.$sale->id" :url="$payTo.'/doc'" :fields="['invoice' => (string) $sale->id]" :deal="$deal" :more="$slipMore">
                                        @if ($carOwes)
                                            <x-slot:with><x-ui.field name="amount" :id="'slip-'.$sale->id.'-amount'" label="Сумма, ₽" :value="$nums($left($sale))" data-digits-decimals-value="2"/></x-slot:with>
                                        @endif
                                    </x-deal.pay-doc>
                                </div>
                            @endif
                        @elseif ($supplierDocs)
                            @if ($supplierStep && $cityGap)
                                <x-deal.signing-city :deal="$deal" pay :action="$cityTo['action']" :search="$cityTo['search']"/>
                            @endif
                            @if ($supplierUntil || $supplierFiles->isNotEmpty() || $proofs->isNotEmpty() || $stepProofs->isNotEmpty() || ($supplierStep && $cityHere && ! $cityGap))
                                <div class="list">
                                    @if ($supplierUntil)
                                        <div class="row"><span class="min-w-0 flex-1">Оплату ждут</span><span @class(['text-danger' => \App\Offers\SupplierInvoice::late($supplierUntil)])>до {{ $supplierUntil->format('d.m') }}</span></div>
                                    @endif
                                    @foreach ($supplierFiles as $f)
                                        <x-ui.file name="Счёт поставщика" :mime="$f->mime_type" :bytes="$f->size" :size="'от '.$f->created_at->timezone('Europe/Moscow')->format('d.m')" href="/files/{{ $f->id }}" download class="row"/>
                                    @endforeach
                                    {{-- Свои листы — именем, как приложил, с «⋯ → Убрать» (04.12.2026, `x-deal.own-file`). --}}
                                    @foreach ($proofs->concat($stepProofs) as $m)
                                        <x-deal.own-file :media="$m" :deal="$deal" :action="'/deals/'.$deal->id.'/files/'.$m->id" class="row"/>
                                    @endforeach
                                    @if ($supplierStep && $cityHere && ! $cityGap)
                                        <x-deal.signing-city :deal="$deal" pay :action="$cityTo['action']" :search="$cityTo['search']"/>
                                    @endif
                                </div>
                            @endif
                            {{-- Лист уже приложен, а шаг не отвечен (приложили до 18.11) — ответ шага «Оплатил, документ приложен». --}}
                            @if ($supplierStep && $stepProofs->isNotEmpty() && ! $cityGap)
                                <div>@include('cabinet.deals.exits', ['exits' => $deal->managerExits($requirement->stage)])</div>
                            @endif
                            @if ($supplierStep && $cityGap)
                                <div class="sheet-foot"><x-ui.attach label="Приложить документ об оплате" disabled/></div>
                            @elseif ($supplierStep)
                                <div class="sheet-foot">
                                    <x-deal.pay-doc :id="'supplier-proof-'.$deal->id" :url="'/deals/'.$deal->id.'/files/doc'" :deal="$deal" :more="$stepProofs->isNotEmpty()"/>
                                </div>
                            @elseif ($paidProof)
                                {{-- Ещё документ к той же оплате (18.12.2026): шаг не трогаем, сотрудникам — уведомление переслать поставщику. --}}
                                @if ($proofAsk)<p class="text-sm text-ink-muted">{{ $proofAsk->text }}</p>@endif
                                <div class="sheet-foot">
                                    <x-deal.pay-doc :id="'paid-proof-'.$deal->id" :url="'/deals/'.$deal->id.'/pay-proof/doc'" :deal="$deal" more :label="$proofAsk ? 'Приложить новый документ' : null"/>
                                </div>
                            @endif
                        @endif
                    </x-slot:bill>
                    <x-slot:cash>
                        @if ($carOwes && ! $cityGap)
                            <x-deal.cash-form :id="$carId" :action="$payTo" :left="$left($sale)" :fields="['way' => 'cash', 'invoice' => $sale->id]"/>
                        @endif
                    </x-slot:cash>
                    <x-slot:history>
                        @if ($ours && $sale && $salePayments->isNotEmpty())
                                @foreach ($salePayments as $p)
                                    <x-money.payment :payment="$p" :slip="'/account/money/invoices/'.$sale->id.'/payments/'.$p->id.'/slip'"/>
                                @endforeach
                        @endif
                    </x-slot:history>
                </x-deal.pay-row>
                @endif

                {{-- Подбор, когда он не внутри счёта за ТС: СБП или картой, счётом-договором, наличными. Способы друг друга не отменяют
                     (`IssueFeeContract`). --}}
                @if ($feeShown)
                    @php
                        $feeWays = $feePay ? \App\Billing\Actions\IssueFeeContract::ways($selection, $me, link: \App\Billing\Acquiring\PayLink::eligible($selection)) : ['link' => 'СБП или картой'];
                        $feeWay = match (true) {
                            ! $feePay => null,
                            $oldPay($selection) === 'cash' => 'cash',
                            (int) old('fee_contract') === $selection->id, $oldPay($selection) === 'transfer', $oldPay($selection) === null && $selection->isFeeContract() => 'bill',
                            default => 'link',
                        };
                        $feeSum = $selection ? (float) $selection->total : ($deal->rewardPending() ? null : (float) $deal->ours());
                    @endphp
                    <x-deal.pay-row :id="$feeId" name="Услуги подбора" title="Оплата услуг подбора" :wait="$due ? 'счёт не выставлен' : ''" :ways="$feeWays" :way="$feeWay" :done="$feeDone" :open="$feeOpen" :total="$feeSum" :paid="(float) ($selection?->paid ?? 0)"
                        :left="$selection ? ($left($selection) > 0 ? $left($selection) : ($feeDone ? $feeSum : $selection->remaining())) : $feeSum"
                        :state="$feePay ? null : ($feeDone ? 'оплачено' : ($stateOf($selection)[0] ?? null))">
                        <x-slot:link>
                            @if ($feePay && $feeLink)
                                <div class="list"><x-ui.share-link variant="row" :url="$feeLink->url()" :title="$feeLink->title()" :text="$feeLink->message()" label="Ссылка на оплату" done="Ссылка на оплату в буфере" :share="false"/></div>
                                <div class="sheet-foot"><a href="{{ $feeLink->url() }}" target="_blank" rel="noopener" data-turbo="false" class="btn btn-accent w-full">Оплатить {{ Money::rub($feeLink->amount) }}</a></div>
                            @elseif ($feePay)
                                <form method="post" action="{{ $payTo }}">
                                    @csrf<input type="hidden" name="way" value="link"><input type="hidden" name="invoice" value="{{ $selection->id }}">
                                    <x-ui.sheet-foot>Получить ссылку на оплату</x-ui.sheet-foot>
                                </form>
                            @endif
                        </x-slot:link>
                        <x-slot:bill>
                            @if ($feePay && $selection->isFeeContract())
                                <div class="list"><x-deal.fee-contract-file :deal="$deal" :invoice="$selection" :href="'/account/invoices/'.$selection->id.'/pdf'.$selection->pdfStamp()"/></div>
                                <div class="sheet-foot">
                                    <x-deal.pay-doc :id="'slip-'.$selection->id" :url="$payTo.'/doc'" :fields="['invoice' => (string) $selection->id]" :deal="$deal" what="Документ об оплате подбора">
                                        <x-slot:with><x-ui.field name="amount" :id="'slip-'.$selection->id.'-amount'" label="Сумма, ₽" :value="$nums($left($selection))" data-digits-decimals-value="2"/></x-slot:with>
                                    </x-deal.pay-doc>
                                </div>
                            @elseif ($feePay)
                                <div class="sheet-foot"><x-deal.fee-contract :deal="$deal" :invoice="$selection" button="btn btn-accent w-full"/></div>
                            @endif
                        </x-slot:bill>
                        <x-slot:cash>
                            @if ($feePay)<x-deal.cash-form :id="$feeId" :action="$payTo" :left="$left($selection)" :fields="['way' => 'cash', 'invoice' => $selection->id]"/>@endif
                        </x-slot:cash>
                        <x-slot:history>
                            @if ($feePayments->isNotEmpty())
                                    @foreach ($feePayments as $p)
                                        <x-money.payment :payment="$p" :slip="'/account/money/invoices/'.$selection->id.'/payments/'.$p->id.'/slip'"/>
                                    @endforeach
                            @endif
                        </x-slot:history>
                        <x-slot:files>
                            @if ($feePayments->isNotEmpty() && ! $feePay && $selection->isFeeContract())<x-billing.pdf-button :invoice="$selection" :url="'/account/invoices/'.$selection->id.'/pdf'.$selection->pdfStamp()"/><x-deal.fee-act :invoice="$selection"/>@endif
                        </x-slot:files>
                    </x-deal.pay-row>
                @endif
            </div>
            @endif
            @error('slip')<p class="field-error">{{ $message }}</p>@enderror
        </div>

        {{-- Покупатель и договор — строками одной плашки, под ними «Приложить подписанный договор» (на шаге договора лаймовая). --}}
        @php
            $contractHere = $contractRow && ($cb || $signedFiles->isNotEmpty() || $contract->blank()) && ($picking || $contract->shownToManager());
            $pickBlock = $buyerShown && $pickHere && ! ($optionalBuyer && ! $cb);
        @endphp
        @if ($pickBlock)
            {{-- Якорь шапки шага «Указать покупателя» (`Offers\Turn::BUYER_TARGET`, 11.12.2026). --}}
            <div class="box" id="deal-buyer">
                <h2 class="box-title">Покупатель</h2>
                @include('cabinet.deals.buyer-picker')
            </div>
        @endif
        @if (($buyerShown && ! $pickBlock) || $contractHere)
            <div class="box">
                <div class="list">
                    @if ($buyerShown && ! $pickBlock)
                        <div id="deal-buyer">
                            @if ($pickHere)
                                @php $draftParty = $contract->draftParty; @endphp
                                <div class="contents" data-controller="sheet">
                                    <button type="button" class="row w-full text-left" data-action="sheet#open">
                                        <x-ui.row-icon name="person"/>
                                        <span class="min-w-0 flex-1"><span class="block">Покупатель</span><span @class(['row-sub', 'text-danger' => $draftParty])>{{ $draftParty ? 'Не сохранён' : 'Не обязательно' }}</span></span>
                                        <x-ui.chevron/>
                                    </button>
                                    <x-ui.sheet id="deal-buyer-optional" title="Покупатель" :open="request()->boolean('buyer')">
                                        @include('cabinet.deals.buyer-picker')
                                    </x-ui.sheet>
                                </div>
                            @else
                                @include('cabinet.deals.contract', ['part' => 'buyer', 'embedded' => true, 'labels' => true, 'capped' => true, 'after' => ''])
                            @endif
                        </div>
                    @endif
                    @if ($contractHere)
                        @php
                            $shown = $contract->shownToManager() || ($contract->shown_at && \App\Offers\ContractEdit::has($deal));
                            $canSign = $live && \App\Offers\Actions\AttachSignedContract::allows($deal);
                            $dealWord = match (true) {
                                $signedFiles->isNotEmpty() => 'подписан',
                                $contract->blank() => 'наш шаблон или свой',
                                $shown => $canSign ? 'нужна подпись' : 'готов',
                                $contract->missing() && ! $cbReady => 'нужны данные покупателя',
                                default => 'в обработке',
                            };
                        @endphp
                        @if ($shown)
                            @php $dkp = new \App\Offers\DkpDocument($contract); @endphp
                            <x-deal.dkp-file :deal="$deal" :title="$contract->isTemplate() ? 'Шаблон договора и акта' : 'Договор'" :note="$dkp->number() ? '№ '.$dkp->number().', '.$dealWord : mb_ucfirst($dealWord)" class="row"/>
                        @elseif ($signedFiles->isEmpty())
                            <div class="row"><x-ui.row-icon name="document"/><span class="min-w-0 flex-1"><span class="block">Договор</span><span class="row-sub">{{ mb_ucfirst($dealWord) }}</span></span></div>
                        @endif
                        @if ($signedFiles->isNotEmpty())
                            <x-deal.signed-contract :deal="$deal" :base="'/deals/'.$deal->id" bare own/>
                        @elseif ($canSign)
                            <div class="send-under"><x-deal.attach-signed :deal="$deal" :base="'/deals/'.$deal->id"/></div>
                        @endif
                    @endif
                </div>
                @error('files')<p class="field-error">{{ $message }}</p>@enderror
                @error('files.*')<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @endif

        @include('cabinet.deals.money-reward')
</div>

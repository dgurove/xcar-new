{{-- Деньги и документы сделки менеджеру — ОДИН блок у всех схем и на всех шагах (18.11.2026, владелец: «надо везде блок нормальный
     с суммами, счётом, договором, покупателем и ссылкой на оплату подбора»; «всегда СНАЧАЛА счёт, потом договор, и лежать они
     должны ВМЕСТЕ»; «по ссылке за машину НИКОГДА не платят — только по счёту или наличными; по ссылке только подбор»). Стоит
     сразу под шагом (`cabinet.deals.show`, гараж — `garage.cars.show`); чек-листа договора, карточек «Договор и счёт»,
     «Договор уже подписан?», «Укажите покупателя» и денег справа больше нет — всё здесь, порядком CRM («Продажа»):
     сумма сделки → «Оплата ТС» (кому, покупатель, способ оплаты со счётом, договор) → «Оплата услуг подбора» (способ оплаты: СБП или
     картой, счёт-договор, наличные) → вознаграждение, каждое своей карточкой (27.12.2026, владелец: «на экране не очевидно, что речь
     именно об оплате подбора»; способ — строкой с меню, `x-deal.pay-way`). Дело шага менеджера — главной кнопкой здесь же: платёжка, подписанный договор.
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
    $buyers = \App\Support\People::buyersOf($me);
    // Шаг договора: подписанный — главной кнопкой (приложенный закрывает шаг сам, `MarkContractSigned`).
    $signStep = $live && $requirement?->asks === \App\Workflow\Asks::Document && $requirement->stage?->aboutContract() && ! $requirement->stage->isPayStep();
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
    $carTitle = $ours ? ($sale?->seller ?? $deal->seller())->config()['name'] : ($scheme === DealScheme::Insurer ? 'Поставщику' : 'Собственнику');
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
        @if ($sumShown || $offsetShown)
            <div class="box deal-money-line flex flex-col gap-2">
                @if ($sumShown)<div class="flex items-baseline gap-3"><span class="min-w-0 flex-1">Сумма сделки</span><span class="nums shrink-0 text-lg font-semibold">{{ Money::rub($deal->salePrice()) }}</span></div>@endif
                @if ($offsetShown)<div class="flex items-baseline gap-3"><span class="min-w-0 flex-1">Взаимозачёт со страховой</span><span class="nums shrink-0 text-ink-muted">−{{ Money::rub($deal->offset()) }}</span></div>@endif
            </div>
        @endif

        {{-- За ТС: кому, сумма, состояние; ниже покупатель, счёт, договор, оплаты и кнопки — одной группой. --}}
        <div class="box deal-money-card">
            {{-- Состояние денег — словом подписи «Счёт» ниже (19.11.2026), в шапке только что и сколько. --}}
            <div class="deal-money-head">
                <span class="min-w-0 flex-1">Оплата ТС</span>
                <span @class(['nums shrink-0', 'font-normal text-ink-muted' => $carSum === null])>{{ $carSum !== null ? Money::rub((int) $carSum) : 'уточним' }}</span>
            </div>

            @php ob_start(); @endphp
            @if ($buyerShown)
                {{-- Якорь шапки шага «Указать покупателя» (`Offers\Turn::BUYER_TARGET`, 11.12.2026). --}}
                <div id="deal-buyer">
                    @if ($pickHere && $optionalBuyer && ! $cb)
                        @php $draftParty = $contract->draftParty; @endphp
                        <div class="contents" data-controller="sheet">
                            <div class="list">
                                <button type="button" class="row w-full text-left" data-action="sheet#open">
                                    <x-ui.row-icon name="person"/>
                                    <span class="min-w-0 flex-1"><span class="block">Покупатель</span><span @class(['row-sub', 'text-urgent' => $draftParty])>{{ $draftParty ? 'не сохранён' : 'не обязательно' }}</span></span>
                                    <x-ui.chevron/>
                                </button>
                            </div>
                            <x-ui.sheet id="deal-buyer-optional" title="Покупатель" :open="request()->boolean('buyer')">
                                @include('cabinet.deals.buyer-picker')
                            </x-ui.sheet>
                        </div>
                    @elseif ($pickHere)
                        <div class="list-cap !px-0">Покупатель</div>
                        @include('cabinet.deals.buyer-picker')
                    @else
                        @include('cabinet.deals.contract', ['part' => 'buyer', 'embedded' => true, 'labels' => true, 'capped' => true, 'after' => ''])
                    @endif
                </div>
            @endif

            @php $buyerBlock = trim(ob_get_clean()); @endphp

            {{-- Счёт и договор — своими группами с подписью и состоянием справа (19.11.2026, владелец: «разделить на строки, подписать
                 красиво»), как «Покупатель»: «Счёт — к оплате до 03.12», «Договор — готов». Кнопки — под строкой документа и не уходят,
                 пока счёт не оплачен целиком (владелец: «вдруг он часть оплатил, а потом доприложил ещё»): приложил — «Приложить ещё». --}}
            @php
                $carPay = ! $checking && $ours && $sale && $mine && $sale->state === InvoiceState::Issued && $sale->remaining() > 0;
                $saleWord = $ours && ($sale || $cb) ? ($checking && $sale ? ['проверяем оплату', 'muted'] : \App\Billing\DocWord::manager($sale, $cbReady)) : null;
                // «Ещё» — когда документ уже есть: заявка без документа (или документ убрали в CRM, 05.12.2026) — «Приложить документ».
                $slipMore = $sale && $salePayments->contains(fn ($p) => $p->state !== \App\Billing\PaymentState::Claimed || $p->slip() !== null);
                $saleNo = $sale ? (str_starts_with($sale->label(), '№') ? $sale->label() : '№ '.$sale->label()) : null;
            @endphp
            @php ob_start(); @endphp
            @if ($saleWord)
                <div>
                    <x-deal.doc-cap label="Счёт" :state="$saleWord[0]" :tone="$saleWord[1]"/>
                    @if ($sale)
                        <div class="list">
                            {{-- К оплате — строкой, что открывает «по счёту» с PDF и QR; оплачен — файлом. --}}
                            @if ($carPay)
                                <div class="contents" data-controller="sheet">
                                    <button type="button" class="row w-full text-left" data-action="sheet#open">
                                        <x-ui.file-icon name="schet.pdf"/><span class="min-w-0 flex-1 truncate">Счёт {{ $saleNo }} <span class="text-ink-muted">от {{ \App\Support\Ago::day($sale->issued_at) }}</span></span><x-ui.chevron/>
                                    </button>
                                    <x-billing.pay-sheet :id="'pay-'.$sale->id.'-transfer'" pick="transfer" only :invoices="collect([$sale])" :action="'/account/money/deals/'.$deal->id.'/pay'" pdf="/account/invoices/{id}/pdf" :buyers="$buyers"
                                        :open="($errors->any() && old('way') === 'transfer' && old('invoice') == $sale->id) || request()->boolean('pay') || (int) request('invoice') === $sale->id"/>
                                </div>
                            @else
                                <x-ui.file :name="'Счёт '.$saleNo" mime="application/pdf" :href="'/account/invoices/'.$sale->id.'/pdf'.$sale->pdfStamp()" download class="row"/>
                            @endif
                            @if ($checking && $cityHere)
                                <x-deal.signing-city :deal="$deal" :action="'/deals/'.$deal->id.'/signing-city'" :search="'/deals/'.$deal->id.'/signing-city/places'"/>
                            @endif
                            @if ($carPay && $cityHere)
                                <div class="send-under">
                                    <x-deal.signing-city :deal="$deal" step="1" :action="'/deals/'.$deal->id.'/signing-city'" :search="'/deals/'.$deal->id.'/signing-city/places'"/>
                                    {{-- Город выбран — он строкой (`x-deal.signing-city`), «1 / 2» не нужны. --}}
                                    @if ($cityGap)
                                        <p class="signing-city-q mt-4 is-off"><span class="signing-city-num is-wait">2</span><span>Документ об оплате</span></p>
                                    @endif
                                </div>
                            @endif
                            @if ($carPay && $cityGap)
                                <div class="send-under">
                                    <button type="button" class="btn btn-s btn-quiet w-full gap-2 opacity-50" disabled><x-ui.icon name="attach" class="size-4"/>Приложить документ об оплате</button>
                                    <p class="field-error">Сначала нужен город подписания</p>
                                </div>
                            @elseif ($carPay)
                                <div class="send-under">
                                    {{-- «Приложить» одним документом (24.11.2026, `x-ui.photo-pdf`): фото и файлы — одно платёжное поручение
                                         чеком «я оплатил» на остаток (`MoneyController::payDoc`). --}}
                                    <x-ui.photo-pdf :id="'slip-'.$sale->id" :url="'/account/money/deals/'.$deal->id.'/pay/doc'" :fields="['invoice' => (string) $sale->id]" title="Документ об оплате"
                                        :name="'Документ об оплате '.$deal->offer->title()" icon="attach" always :label="$slipMore ? 'Приложить ещё' : 'Приложить документ об оплате'"
                                        :button="\Illuminate\Support\Arr::toCssClasses(['btn btn-s w-full gap-2', 'btn-accent' => $left($sale) > 0, 'btn-quiet' => $left($sale) <= 0])"/>
                                </div>
                            @endif
                        </div>
                        @error('slip')<p class="field-error">{{ $message }}</p>@enderror
                    @endif
                </div>
            @endif
            @php $saleDoc = trim(ob_get_clean()); @endphp
            @if (! $carPay)
                <x-deal.pay-way :id="'car-way-'.$deal->id" :ways="$toSupplier && ! $ours && $scheme === DealScheme::Insurer ? ['bill' => 'По счёту'] : []" :to="$carTitle"/>
                {!! $buyerBlock !!}
                {!! $saleDoc !!}
            @else
                {{-- Пока не выбран город подписания, платят только по счёту: город спрашиваем перед документом об оплате. --}}
                <x-deal.pay-way :id="'car-way-'.$sale->id" :ways="array_filter(['bill' => 'По счёту', 'cash' => $cityGap ? null : 'Наличными'])" :way="$errors->any() && old('way') === 'cash' && old('invoice') == $sale->id ? 'cash' : 'bill'" :to="$carTitle">
                    <x-slot:under>{!! $buyerBlock !!}</x-slot:under>
                    <x-slot:bill>{!! $saleDoc !!}</x-slot:bill>
                    <x-slot:cash>
                        <div class="contents" data-controller="sheet">
                            <button type="button" class="btn btn-accent btn-s w-full" data-action="sheet#open">Отдал за ТС наличными…</button>
                            <x-billing.pay-sheet :id="'pay-'.$sale->id.'-cash'" pick="cash" only :invoices="collect([$sale])" :action="'/account/money/deals/'.$deal->id.'/pay'" pdf="/account/invoices/{id}/pdf" :buyers="$buyers"
                                :open="$errors->any() && old('way') === 'cash' && old('invoice') == $sale->id"/>
                        </div>
                    </x-slot:cash>
                </x-deal.pay-way>
            @endif
            {{-- Что уже внесено: платёжки, наличные, переводы. --}}
            @if ($saleWord && $sale && $salePayments->isNotEmpty())
                <div class="list">
                    @foreach ($salePayments as $p)
                        <x-money.payment :payment="$p" :slip="'/account/money/invoices/'.$sale->id.'/payments/'.$p->id.'/slip'"/>
                    @endforeach
                </div>
            @endif

            {{-- Поставщику (ДКП, «страховой напрямую»): его счёт и наши платёжки. Платёжка — ответ шага, закрывает его сама; кнопка
                 не уходит — «Приложить ещё». --}}
            @if (! $ours && ($supplierFiles->isNotEmpty() || $proofs->isNotEmpty() || $stepProofs->isNotEmpty() || $supplierStep))
                <div>
                    <x-deal.doc-cap label="Счёт поставщика" :state="$carState[0] ?? null" :tone="($carState[1] ?? '') === 'text-open' ? 'ok' : 'muted'"/>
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
                        @if ($paidProof && ! $supplierStep)
                            {{-- Ещё документ к той же оплате (18.12.2026): шаг не трогаем, сотрудникам — уведомление переслать поставщику. --}}
                            <div class="send-under">
                                @if ($proofAsk)<p class="mb-3 text-sm text-ink-muted">{{ $proofAsk->text }}</p>@endif
                                <x-ui.photo-pdf :id="'paid-proof-'.$deal->id" :url="'/deals/'.$deal->id.'/pay-proof/doc'" title="Документ об оплате" :name="'Документ об оплате '.$deal->offer->title()" icon="attach" always
                                    :label="$proofAsk ? 'Приложить новый документ' : 'Приложить ещё'"
                                    :button="\Illuminate\Support\Arr::toCssClasses(['btn btn-s w-full gap-2', 'btn-accent' => $proofAsk, 'btn-quiet' => ! $proofAsk])"/>
                            </div>
                        @endif
                        @if ($supplierStep && $cityHere)
                            <div class="send-under">
                                <x-deal.signing-city :deal="$deal" step="1" :action="'/deals/'.$deal->id.'/signing-city'" :search="'/deals/'.$deal->id.'/signing-city/places'"/>
                                <p @class(['signing-city-q mt-4', 'is-off' => $cityGap])><span @class(['signing-city-num', 'is-wait' => $cityGap])>2</span><span>Документ об оплате</span></p>
                            </div>
                        @endif
                        @if ($supplierStep && $cityGap)
                            <div class="send-under">
                                <button type="button" class="btn btn-s btn-quiet w-full gap-2 opacity-50" disabled><x-ui.icon name="attach" class="size-4"/>Приложить документ об оплате</button>
                                <p class="field-error">Сначала нужен город подписания</p>
                            </div>
                        @elseif ($supplierStep)
                            {{-- «Приложить» одним документом (24.11.2026, `x-ui.photo-pdf`): фото и файлы — один документ об оплате. --}}
                            <div class="send-under">
                                <x-ui.photo-pdf :id="'supplier-proof-'.$deal->id" :url="'/deals/'.$deal->id.'/files/doc'" title="Документ об оплате" :name="'Документ об оплате '.$deal->offer->title()" icon="attach" always
                                    :label="$stepProofs->isEmpty() ? 'Приложить документ об оплате' : 'Приложить ещё'"
                                    :button="\Illuminate\Support\Arr::toCssClasses(['btn btn-s w-full gap-2', 'btn-accent' => $stepProofs->isEmpty(), 'btn-quiet' => $stepProofs->isNotEmpty()])"/>
                            </div>
                        @endif
                    </div>
                    {{-- Лист уже приложен, а шаг не отвечен (приложили до 18.11) — ответ шага «Оплатил, документ приложен». --}}
                    @if ($supplierStep && $stepProofs->isNotEmpty() && ! $cityGap)<div class="mt-3">@include('cabinet.deals.exits', ['exits' => $deal->managerExits($requirement->stage)])</div>@endif
                </div>
            @endif

            {{-- Договор — сразу за счётом, своей группой: «в обработке», «готов» (файл Word или PDF), «подписан». Подписанный — строкой
                 и кнопкой «Приложить подписанный» / «Приложить ещё» (на шаге договора — лаймовой). --}}
            @if ($contractRow && ($cb || $signedFiles->isNotEmpty() || $contract->blank()) && ($picking || $contract->shownToManager()))
                @php
                    $shown = $contract->shownToManager() || ($contract->shown_at && \App\Offers\ContractEdit::has($deal));
                    $dealWord = match (true) {
                        $signedFiles->isNotEmpty() => ['подписан', 'ok'],
                        $contract->blank() => ['наш шаблон или свой', 'muted'],
                        $shown => ['готов', 'ok'],
                        $contract->missing() && ! $cbReady => ['нужны данные', 'bad'],
                        default => ['в обработке', 'muted'],
                    };
                    $canSign = $live && \App\Offers\Actions\AttachSignedContract::allows($deal);
                @endphp
                <div>
                    <x-deal.doc-cap label="Договор" :state="$dealWord[0]" :tone="$dealWord[1]"/>
                    {{-- Строк нет (договор ещё у нас) — одна кнопка без плашки вокруг (19.11.2026, владелец: «кривая вёрстка»). --}}
                    @if (! $shown && $signedFiles->isEmpty() && $canSign)
                        <x-deal.attach-signed :deal="$deal" :base="'/deals/'.$deal->id" :primary="$signStep" wide/>
                    @elseif ($shown || $signedFiles->isNotEmpty())
                        <div class="list">
                            @if ($shown)
                                @php $dkp = new \App\Offers\DkpDocument($contract); @endphp
                                <x-deal.dkp-file :deal="$deal" :title="$contract->isTemplate() ? 'Шаблон договора и акта' : 'Договор'.($dkp->number() ? ' № '.$dkp->number() : ' купли-продажи')" class="row"/>
                            @endif
                            @if ($signedFiles->isNotEmpty())
                                <x-deal.signed-contract :deal="$deal" :base="'/deals/'.$deal->id" bare own/>
                            @elseif ($canSign)
                                <div class="send-under"><x-deal.attach-signed :deal="$deal" :base="'/deals/'.$deal->id" :primary="$signStep" wide/></div>
                            @endif
                        </div>
                        @error('files')<p class="field-error">{{ $message }}</p>@enderror
                        @error('files.*')<p class="field-error">{{ $message }}</p>@enderror
                    @endif
                </div>
            @endif
        </div>

        {{-- Подбор — своей карточкой, когда он не внутри счёта за ТС (27.12.2026): СБП или картой, счётом-договором, наличными. Способы друг
             друга не отменяют (`IssueFeeContract`). --}}
        @if ($direct || $selection)
            @php
                $feePay = $payable($selection);
                $feeState = $stateOf($selection);
                $feePayments = $selection ? $selection->allPayments()->get()->reject(fn ($p) => $p->source === \App\Billing\PaymentSource::Offset) : collect();
            @endphp
            <div class="box deal-money-card">
                <div>
                    <div class="deal-money-head">
                        <span class="min-w-0 flex-1">Оплата услуг подбора</span>
                        @if ($selection || ! $deal->rewardPending())<span class="nums shrink-0">{{ Money::rub((int) ($selection ? $selection->total : $deal->ours())) }}</span>@else<span class="shrink-0 font-normal text-ink-muted">уточним</span>@endif
                    </div>
                    @if ($feeState)<div @class(['text-sm', $feeState[1]])>{{ $feeState[0] }}</div>@endif
                </div>
                @if ($feePay)
                    @php
                        $payTo = '/account/money/deals/'.$deal->id.'/pay';
                        $feeOld = $errors->any() && old('invoice') == $selection->id ? old('way') : null;
                        $feeWay = match (true) {
                            $feeOld === 'cash' => 'cash',
                            (int) old('fee_contract') === $selection->id, $feeOld === 'transfer', $feeOld === null && $selection->isFeeContract() => 'bill',
                            default => 'link',
                        };
                    @endphp
                    <x-deal.pay-way :id="'fee-way-'.$selection->id" :way="$feeWay" :ways="\App\Billing\Actions\IssueFeeContract::ways($selection, $me, link: \App\Billing\Acquiring\PayLink::eligible($selection))">
                        <x-slot:link>
                            <div class="contents" data-controller="sheet">
                                <button type="button" class="btn btn-accent btn-s w-full" data-action="sheet#open">Оплатить подбор</button>
                                <x-billing.pay-sheet :id="'pay-'.$selection->id.'-link'" pick="link" only :invoices="collect([$selection])" :action="$payTo" pdf="/account/invoices/{id}/pdf" :buyers="$buyers"
                                    :open="session('open-link') === $selection->openLink()?->id && $selection->openLink() !== null"/>
                            </div>
                        </x-slot:link>
                        <x-slot:bill>
                            @if ($selection->isFeeContract())
                                <div class="list"><x-deal.fee-contract-file :deal="$deal" :invoice="$selection" :href="'/account/invoices/'.$selection->id.'/pdf'.$selection->pdfStamp()"/></div>
                                <div class="contents" data-controller="sheet">
                                    <button type="button" class="btn btn-accent btn-s w-full" data-action="sheet#open">Оплатил подбор по счёту…</button>
                                    <x-billing.pay-sheet :id="'pay-'.$selection->id.'-transfer'" pick="transfer" only :invoices="collect([$selection])" :action="$payTo" pdf="/account/invoices/{id}/pdf" :buyers="$buyers"
                                        :open="$feeOld === 'transfer'"/>
                                </div>
                            @else
                                <x-deal.fee-contract :deal="$deal" :invoice="$selection" button="btn btn-accent btn-s w-full"/>
                            @endif
                        </x-slot:bill>
                        <x-slot:cash>
                            <div class="contents" data-controller="sheet">
                                <button type="button" class="btn btn-accent btn-s w-full" data-action="sheet#open">Отдал за подбор наличными…</button>
                                <x-billing.pay-sheet :id="'pay-'.$selection->id.'-cash'" pick="cash" only :invoices="collect([$selection])" :action="$payTo" pdf="/account/invoices/{id}/pdf" :buyers="$buyers"
                                    :open="$feeOld === 'cash'"/>
                            </div>
                        </x-slot:cash>
                    </x-deal.pay-way>
                @endif
                @if ($feePayments->isNotEmpty())
                    <div class="list">
                        @if (! $feePay && $selection->isFeeContract())<x-billing.pdf-button :invoice="$selection" :url="'/account/invoices/'.$selection->id.'/pdf'.$selection->pdfStamp()"/><x-deal.fee-act :invoice="$selection"/>@endif
                        @foreach ($feePayments as $p)
                            <x-money.payment :payment="$p" :slip="'/account/money/invoices/'.$selection->id.'/payments/'.$p->id.'/slip'"/>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif

        @include('cabinet.deals.money-reward')
</div>

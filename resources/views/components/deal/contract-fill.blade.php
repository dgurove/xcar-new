{{-- Шторка «Заполнить договор» (04.12.2026, владелец: «удобный ввод недостающих данных прямо в ходе сделки… чтобы там сам документ
     был, можно было открыть посмотреть… и вписать корректно, чтобы документ сформировался и отправить»; было: строки уводили в
     шторку продавца, на страницу за ПТС, в деньги за ценой). Одной формой (`DealContractController::fill`) всё, что вписывается тут
     же (`Offers\ContractFill::here`): продавец ДКП со сканом, ПТС, цена по ДКП, данные покупателя; распознанное уже в полях,
     подсказки из СТС — в пустые с пометкой «из СТС». Документы собственника — рядом (`doc_pane_controller`: на ПК панелью справа,
     на телефоне полосой сверху). Строками в свои шторки остались выбор покупателя, собственник по договору комиссии, реквизиты
     Р.О.С. и цена продажи ПРАЙМ. «Сохранить и отправить менеджеру» — договор станет готов, сразу ему.
     Открывают событием `deal-contract-gaps-{id}:open`: строка неготового договора (`x-deal.contract-gaps-sheet`), строки «Продажи»
     (`x-deal.contract-gaps`), кнопка дела вкладки (`?contract=1`). На странице одна на сделку (`ContractFill::once`). --}}
@props(['deal'])
@php
    use App\Offers\DealContract;
    $contract = DealContract::for($deal)->loadMissing(['buyer.party', 'seller']);
    $missing = $contract->missing();
    $id = 'deal-contract-gaps-'.$deal->id;
    $form = $id.'-form';
    $base = '/work/deals/'.$deal->id;
    $buyer = $contract->buyer;
    $staff = (bool) auth()->user()?->canEditDeals();
    $buyerData = $buyer && $deal->isLive() && array_intersect($missing, ['данные покупателя', 'скан паспорта покупателя']);
    $party = $buyerData ? ($buyer->party ?? \App\Billing\Party::forUser($buyer)) : null;
    $ros = $contract->form() === 'ros';
    ['seller' => $sellerHere, 'pts' => $ptsHere, 'price' => $priceHere] = \App\Offers\ContractFill::here($deal, auth()->user(), $missing);
    $help = ($sellerHere || $ptsHere) ? new \App\Offers\ContractFill($deal) : null;
    $docs = $help ? $help->docs($missing) : collect();
    $ptsHint = $ptsHere ? $help->pts() : null;
    // Подсказки из СТС — только в пустое (`ContractFill`); пометка «из СТС» у подписи поля.
    $seller = $contract->seller;
    $sellerShown = $sellerHere ? ($seller ? clone $seller : new \App\Billing\Party(['kind' => \App\Billing\PartyKind::Person, 'name' => $deal->offer->insured_name])) : null;
    $from = [];
    if ($sellerShown && blank($sellerShown->reg_address) && ($o = $help->owner($sellerShown->name))) {
        $sellerShown->reg_address = $o['address'];
        $from['reg_address'] = 'из СТС';
        if (blank($sellerShown->name) && $o['name']) {
            [$sellerShown->name, $from['name']] = [$o['name'], 'из СТС'];
        }
    }
    // Остальное — строками в свои шторки (`emit`) или ссылкой.
    $rows = array_filter([
        in_array('покупатель', $missing, true) ? ['Покупатель', 'не выбран', 'deal-buyer-pick-'.$deal->id.':open', null] : null,
        in_array('данные собственника', $missing, true) || (in_array('данные продавца', $missing, true) && ! $ros && ! $sellerHere)
            ? [$deal->isDkp() ? 'Продавец' : 'Собственник', 'нет данных', (\App\Offers\Actions\SetDealOwner::allows($deal) ? 'deal-owner-' : 'dkp-').$deal->id.':open', null] : null,
        // Реквизиты Р.О.С. — «Контрагенты» парковки (`Position::gapAction`); цена покупателя с гаражом — шторкой цены гаража
        // (`sale-price`, шторки денег сделки у него нет — `moneyEditableBy`). 04.12.2026: обе строки были красными без выхода.
        in_array('данные продавца', $missing, true) && $ros ? ['Реквизиты Р.О.С.', 'нет', null, \App\Workflow\Position::gapAction('ros_requisites', $deal)['url']] : null,
        in_array('(Э)ПТС', $missing, true) && ! $ptsHere ? ['ПТС', 'не внесён', null, '/offers/'.$deal->offer->number.'#car-docs'] : null,
        in_array('цена', $missing, true) && ! $priceHere ? ['Цена продажи', 'не указана', ($deal->moneyEditableBy(auth()->user()) ? 'deal-money-'.$deal->id : 'sale-price').':open', null] : null,
    ]);
    $fields = $sellerHere || $ptsHere || $priceHere || $buyerData;
    // Договор станет готов этой формой — «Сохранить и отправить менеджеру» (сервер ещё раз проверит, `fill`).
    $send = $fields && ! $rows && $deal->buyer_id && $staff;
    // Кнопка дела «Заполнить» вкладки (`?contract=1`, `Position::todo`) — шторка открыта сразу.
    $open = (old('_sheet') === $id && $errors->hasAny(['buyer', 'buyer.*', 'seller.*', 'vehicle.*'])) || (request()->boolean('contract') && ($fields || $rows));
@endphp
<div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
    <x-ui.sheet :id="$id" title="Заполнить договор" :open="$open" tall>
        @if ($rows)
            <div class="list mb-4">
                @foreach ($rows as [$label, $value, $event, $href])
                    @if ($href)
                        <x-deal.sale-row :label="$label" :value="$value" tone="danger" :href="$href"/>
                    @elseif ($event)
                        <x-deal.sale-row :label="$label" :value="$value" tone="danger" class="w-full text-left" data-controller="emit" data-action="sheet#close emit#send" :data-emit-event-param="$event"/>
                    @else
                        <div class="row sale-row"><span class="sale-row-label">{{ $label }}</span><span class="sale-row-value text-danger">{{ $value }}</span></div>
                    @endif
                @endforeach
            </div>
        @endif
        @if ($fields)
            <form method="post" action="{{ $base }}/contract/fill" class="flex flex-col gap-4" id="{{ $form }}">
                @csrf @method('put')
                <input type="hidden" name="_sheet" value="{{ $id }}">
                @error('buyer')<p class="field-error">{{ $message }}</p>@enderror
                {{-- Документы собственника рядом с полями: строка — документ в панели. --}}
                @if ($docs->isNotEmpty())
                    <div class="flex flex-col gap-2" data-controller="doc-pane">
                        <div class="list-cap !px-0">Документы</div>
                        <div class="list">
                            @foreach ($docs as $m)
                                <x-ui.file class="row" :name="$m->file_name" :href="'/files/'.$m->id" :mime="$m->mime_type" :bytes="$m->size" :data-doc-pane-row="$m->id"/>
                            @endforeach
                        </div>
                    </div>
                @endif
                @if ($ptsHere || $priceHere)
                    <div class="flex flex-col gap-3">
                        <div class="list-cap !px-0">Транспортное средство</div>
                        @if ($ptsHere)
                            <x-ui.field name="vehicle[pts]" :id="$id.'-pts'" label="ПТС или ЭПТС" :value="$ptsHint">
                                @if ($ptsHint)
                                    <x-slot:after-label><span class="text-sm text-ink-muted">из СТС</span></x-slot:after-label>
                                @endif
                            </x-ui.field>
                        @endif
                        @if ($priceHere)
                            <x-ui.field name="vehicle[price]" :id="$id.'-price'" label="Цена по ДКП, ₽"/>
                        @endif
                    </div>
                @endif
                @if ($sellerHere)
                    <div class="flex flex-col gap-3">
                        <div class="list-cap !px-0">Продавец, собственник по СТС</div>
                        {{-- Плитки скана — когда скан у продавца есть («Распознать заново», замена); нет — паспорт в «Документах» выше. --}}
                        @if ($seller?->getMedia('passport')->isNotEmpty())<x-billing.passport-scan :party="$seller" :form="$form" prefix="seller"/>@endif
                        <x-billing.passport-fields :party="$sellerShown" prefix="seller" :key="$id.'-seller'" :from="$from"/>
                    </div>
                @endif
                @if ($buyerData)
                    <div class="flex flex-col gap-3">
                        <div class="list-cap !px-0">Покупатель</div>
                        <x-billing.buyer-fields :party="$party" :key="'gaps-buyer-'.$deal->id" :scan="$form" :fallback="$buyer->name" phone/>
                    </div>
                @endif
                <div class="sheet-foot flex flex-col gap-2">
                    @if ($send)
                        <button type="submit" name="then" value="send" class="btn btn-primary w-full">Сохранить и отправить менеджеру</button>
                        <button type="submit" class="btn btn-quiet w-full">Сохранить</button>
                    @else
                        <x-ui.button block>Сохранить</x-ui.button>
                    @endif
                </div>
            </form>
        @else
            <div class="sheet-foot"><button type="button" class="btn btn-ghost w-full" data-action="sheet#close">Закрыть</button></div>
        @endif
    </x-ui.sheet>
</div>

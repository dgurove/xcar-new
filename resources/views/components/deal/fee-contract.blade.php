{{-- «Выставить счёт за подбор…» под способом «По счёту на ИП или ООО» (`x-deal.pay-way`, 27.12.2026, `IssueFeeContract`): кнопка (`again` — пункт
     «⋯» у выставленного, на другого плательщика) и шторка «Кто платит» — ИП и организации менеджера строками
     (чего не хватает счёту — полями под выбранным), «Другой плательщик» — ИНН и карточка файлом. Одна на CRM и сделку менеджера. --}}
@props(['deal', 'invoice', 'button' => 'btn btn-quiet btn-s', 'again' => false])
@if (\App\Billing\Actions\IssueFeeContract::offered($invoice, auth()->user()))
    @php
        $staff = \App\Support\Surface::inCrm();
        $id = 'fee-contract-'.$invoice->id;
        $here = (int) old('fee_contract') === $invoice->id;
        $extra = \App\Http\FeeContractController::extra(request(), $invoice);
        $parties = \App\Billing\Actions\IssueFeeContract::parties($deal, $extra)->when($again, fn ($all) => $all->where('id', '!=', $invoice->party_id)->values());
        $current = $here ? old('payer') : ($parties->isEmpty() ? 'new' : 'party:'.$parties->first()->id);
    @endphp
    <div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
        @unless ($again)<button type="button" {{ $attributes->class($button) }} data-action="sheet#open" aria-controls="{{ $id }}">Выставить счёт за подбор…</button>@endunless
        <x-ui.sheet :id="$id" title="Счёт-договор за подбор" :open="$here && $errors->any()">
            <form method="post" action="{{ $staff ? '/work' : '' }}/deals/{{ $deal->id }}/invoices/{{ $invoice->id }}/fee-contract" enctype="multipart/form-data" class="flex flex-col gap-4" data-controller="reveal" data-ready>
                @csrf
                <input type="hidden" name="fee_contract" value="{{ $invoice->id }}">
                <div>
                    <div class="list-cap !px-0">Кто платит</div>
                    <div class="list max-h-80 overflow-y-auto">
                        @foreach ($parties as $p)
                            <x-people.option :picker="false" :person="['id' => 'party:'.$p->id, 'name' => filled($p->name) ? $p->shortTitle() : 'Новый плательщик', 'sub' => $p->inn ? 'ИНН '.$p->inn : null, 'user' => null]"
                                name="payer" :checked="$current === 'party:'.$p->id" action="reveal#pick"/>
                        @endforeach
                        <label class="row row-check">
                            <x-ui.row-icon name="add" size="s" tone="accent"/>
                            <span class="min-w-0 flex-1 text-accent-text">Другой плательщик</span>
                            <span class="check"><input type="radio" name="payer" value="new" @checked($current === 'new') data-action="reveal#pick"></span>
                        </label>
                    </div>
                    @if ($here)@error('payer')<p class="field-error">{{ $message }}</p>@enderror @endif
                </div>
                @foreach ($parties as $p)
                    @if ($gaps = $p->invoiceGaps())
                        <div class="fields" data-reveal-target="pane" data-reveal-key="party:{{ $p->id }}" @if ($current !== 'party:'.$p->id) hidden @endif>
                            @foreach ($gaps as $key => $label)
                                <x-ui.field :name="'gap['.$key.']'" :id="$id.'-'.$p->id.'-'.$key" :label="$label" :value="null" required/>
                            @endforeach
                        </div>
                    @endif
                @endforeach
                <div class="fields" data-reveal-target="pane" data-reveal-key="new" @if ($current !== 'new') hidden @endif>
                    <x-ui.field name="inn" :id="$id.'-inn'" label="ИНН" required/>
                    <x-ui.file-field name="card" :id="$id.'-card'" label="Карточка с реквизитами" accept=".pdf,.doc,.docx,.rtf,.odt,.jpg,.jpeg,.png,.heic,image/*"/>
                </div>
                <x-ui.sheet-foot>{{ $invoice->isShownToManager() ? 'Выставить' : 'Сделать счёт-договор' }} на {{ \App\Support\Money::rub($invoice->remaining()) }}</x-ui.sheet-foot>
            </form>
        </x-ui.sheet>
    </div>
@elseif (! $again && $why = \App\Billing\Actions\IssueFeeContract::blocked($invoice))
    <p class="text-sm text-ink-muted">{{ $why }}</p>
@endif

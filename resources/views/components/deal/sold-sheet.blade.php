{{-- «Уже продана…» (14.11.2026, владелец: «кнопка в меню, которая отметит все шаги выполненными и отправит в завершённые,
     спрашивая, оплачено ли всё»): договор («Ещё нет» — сделка встаёт на шаге договора и ждёт его обычным ходом), деньги
     менеджера (наши счета: оплачено или висит долг), поставщику (если впереди наша оплата ему), когда продали. Строка «что
     будет» — по ответам (`MarkSoldDeal::run`, панели `reveal`). `POST /work/deals/{id}/sold` → `MarkSoldDeal`. Открывает
     событие deal-sold:open (пункт «⋯» окна и страницы). --}}
@props(['deal'])
@php
    use App\Offers\Actions\MarkSoldDeal;
    use App\Support\Money;
    $offer = $deal->offer;
    // Шторка трижды спрашивает, куда встанет сделка (`MarkSoldDeal::run`): позиции — один раз (16.11.2026, окно сделки).
    $offer?->loadMissing(['positions.stage.block', 'positions.stage.exits.to']);
    // Подбор спрашиваем только у принимающего оплату подбора (08.12.2026, `FeeTakers`): у остальных он остаётся неоплаченным.
    $bills = MarkSoldDeal::unpaid($deal)->filter(fn ($i) => \App\Billing\FeeTakers::may(auth()->user(), $i))->values();
    $owed = (int) round($bills->sum(fn ($i) => $i->remaining()));
    $asksMoney = $bills->isNotEmpty() || ! $deal->agreed();
    $asksSupplier = MarkSoldDeal::asksSupplier($deal);
    // Подбор не оплачен — сделка не закроется, а встанет на «Оплату подбора» (25.12.2026, `Billing\FeeGate`); отметит оплату здесь же
    // тот, кто принимает подбор, — тогда закроется: ответ на вопрос о деньгах и решает.
    $held = \App\Billing\FeeGate::holds($deal);
    $settles = $held && ($feeBills = \App\Billing\FeeGate::bills($deal))->isNotEmpty() && $feeBills->every(fn ($r) => $bills->contains('id', $r['invoice']->id));
    $line = function (bool $signed, bool $paid) use ($deal, $held, $settles) {
        $run = MarkSoldDeal::run($deal, $signed, $paid);

        return match (true) {
            ! $run?->stop => 'Маршрут дальше не идёт, шаг придётся провести вручную',
            $run->closes() && $settles => 'Все шаги отметятся, ТС у покупателя',
            $run->closes() && $held => 'Все шаги отметятся, ТС у покупателя. Подбор не оплачен, сделка встанет на «'.\App\Billing\FeeGate::PAY_STAGE.'»',
            $run->closes() => 'Все шаги отметятся, сделка закроется, ТС у покупателя',
            $run->passed === [] => 'Сделка остаётся на «'.$run->stop->name.'»',
            default => 'Шаги до «'.$run->stop->name.'» отметятся, сделка встанет на нём',
        };
    };
    // Не оплатили поставщику — сделка встанет на шаге нашей оплаты: туда (договор подписан) и пишем.
    $payStop = $asksSupplier ? MarkSoldDeal::run($deal, true, false)?->stop : null;
    // Кому платим — по имени («Мы заплатили Совкомбанку»): «поставщику» читали не глядя (14.11.2026, 666916).
    $vendor = $offer?->vendor?->name ? 'поставщику, '.$offer->vendor->name : 'поставщику';
@endphp
<div data-controller="sheet" data-action="deal-sold:open@window->sheet#open" class="contents">
    <x-ui.sheet id="sold-{{ $deal->id }}" title="Уже продана">
        <form method="post" action="/work/deals/{{ $deal->id }}/sold" class="flex flex-col gap-4">
            @csrf
            <div class="rounded-(--radius-m) bg-surface-2 px-3 py-2.5">
                <div>{{ $offer?->titleWithYear() }}</div>
                <div class="text-sm text-ink-muted">{{ $deal->buyer?->shortName() ?? 'Без менеджера' }}@if ($deal->amount), <span class="text-ink">{{ Money::rub($deal->amount) }}</span>@endif</div>
            </div>
            @if ($asksMoney)
                <div @if ($settles) data-controller="reveal" @endif>
                    <h3 class="list-head">Менеджер нам заплатил{{ $owed ? ', '.Money::rub($owed) : '' }}</h3>
                    <x-ui.segment name="manager_paid" :options="['yes' => 'Да', 'no' => 'Ещё нет']" :value="old('manager_paid')" :pick="$settles"/>
                    @if ($settles)<p class="mt-3 text-sm text-ink-muted" data-reveal-target="pane" data-reveal-key="no" hidden>Сделка не закроется, встанет на «{{ \App\Billing\FeeGate::PAY_STAGE }}»</p>@endif
                    @error('manager_paid')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            @endif
            <div data-controller="reveal" class="flex flex-col gap-3">
                <div>
                    <h3 class="list-head">Договор с покупателем</h3>
                    <x-ui.segment name="signed" :options="['yes' => 'Подписан', 'no' => 'Ещё нет']" :value="old('signed', 'yes')" pick/>
                </div>
                <p class="text-sm text-ink-muted" data-reveal-target="pane" data-reveal-key="yes">{{ $line(true, true) }}</p>
                <p class="text-sm text-ink-muted" data-reveal-target="pane" data-reveal-key="no" hidden>{{ $line(false, true) }}</p>
            </div>
            @if ($asksSupplier)
                <div data-controller="reveal" class="flex flex-col gap-3">
                    <div>
                        <h3 class="list-head">Мы заплатили {{ $vendor }}</h3>
                        <x-ui.segment name="supplier_paid" :options="['yes' => 'Да', 'no' => 'Ещё нет']" :value="old('supplier_paid')" pick/>
                        @error('supplier_paid')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    @if ($payStop)<p class="text-sm text-ink-muted" data-reveal-target="pane" data-reveal-key="no" hidden>Сделка встанет на «{{ $payStop->name }}» и будет ждать нашу оплату</p>@endif
                </div>
            @endif
            <div class="fields">
                <x-ui.field type="date" name="sold_on" :id="'sold-on-'.$deal->id" label="Когда продали" :value="old('sold_on', now()->toDateString())" :max="now()->toDateString()" required/>
            </div>
            @error('deal')<p class="field-error">{{ $message }}</p>@enderror
            <x-ui.sheet-foot type="submit">Отметить проданной</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>

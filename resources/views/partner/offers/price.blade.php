{{-- «Цена» редактора поставщика (08.11.2026, владелец: редактор — «халтура»): на ПК — липкая панель справа, на телефоне —
     карточка под фото. Оценочная — полем строкой (пустое: у машины бывает заявленная стоимость парковки, её не показываем и
     не стираем). **Условия** (01.12.2026, владелец: «условия выставляем МЫ, они, вводя оценку, выбирают условия»; макет 1 —
     «строками с суммой»): строки условий вендора (`Vendors\B2bTerm`, только показанные), у каждой наценка тегом, гарантии и
     сроки тегами, своё текстом и справа закупочная по ней на лету (`value-floor`); выбранная — галкой, она же уходит в форму
     (`b2b_term_id`), закупочную считает сервер (`OfferRequest::payload`). У вендора без условий — закупочная итогом, как было.
     «Сохранить» — на месте (у нас цена уже «Без продажной», у него остаётся); «Отправить 1 100 000 ₽» — сохранить и отдать
     нам, дальше следующая (владелец: «автоматически не отправлять»). --}}
@php
    use App\Vendors\B2bTerm;
    $value = $offer->partner_price_at && $offer->value ? (int) $offer->value : null;
    $chosen = $terms->firstWhere('id', old('b2b_term_id', $offer->partner_price_at ? $offer->b2b_term_id : null)) ?? $terms->first();
    // Срок обязывающего вписывает поставщик, только если выбранное условие не ставит его само (сейчас — у одного условия).
    $bindingByTerm = $terms->count() === 1 && $chosen?->binding_days;
@endphp
<section class="box partner-price-panel">
    <h2 class="box-title">Цена</h2>
    {{-- Оценочная — строкой, как остальные поля (08.11.2026, владелец: «огроменные нахер поля»). Вписанная, но не отправленная
         — его число в поле. --}}
    <div class="fields">
        <div class="field @error('value') field-invalid @enderror">
            <label for="partner-value" class="field-label">Максимальная ставка, ₽</label>
            <input type="text" id="partner-value" name="value" inputmode="decimal" autocomplete="off" enterkeyhint="done" class="field-input nums"
                data-controller="digits" data-action="input->digits#format input->value-floor#sync" data-value-floor-target="value"
                value="{{ \App\Support\OldScalar::get('value', $value ? \App\Support\Money::nums($value) : '') }}">
            @error('value')<span class="field-error">{{ $message }}</span>@enderror
        </div>
    </div>

    @if ($terms->isNotEmpty())
        <div class="partner-terms" role="radiogroup" aria-label="Условия">
            <p class="partner-terms-head">Условия</p>
            @foreach ($terms as $t)
                @php $rules = $t->rules(); $tags = B2bTerm::promises($t->only(['final_price', 'no_auction', 'binding_days', 'pay_days', 'pickup_days'])); @endphp
                <label class="partner-term">
                    <input type="radio" name="b2b_term_id" value="{{ $t->id }}" class="sr-only" @checked($chosen?->is($t))
                        data-rules="@json($rules)" data-value-floor-target="term" data-action="value-floor#pick">
                    <x-ui.icon name="check" class="partner-term-check size-5"/>
                    <span class="partner-term-main">
                        <span class="partner-term-name">{{ $t->name }}</span>
                        <span class="partner-term-tags">
                            <span class="tag" data-value-floor-target="mark" @if (! $value && count($rules) > 1) hidden @endif>{{ $value || count($rules) === 1 ? \App\Offers\Pricing::markup($value ?: 1, $rules) : '' }}</span>
                            @foreach ($tags as $tag)<span class="tag">{{ $tag }}</span>@endforeach
                        </span>
                        @if ($t->note)<span class="partner-term-note">{{ $t->note }}</span>@endif
                    </span>
                    <span class="partner-term-sum nums" data-value-floor-target="sum">{{ $value ? \App\Support\Money::rub($t->floorFrom($value)) : '' }}</span>
                </label>
            @endforeach
        </div>
    @else
        <div class="partner-floor">
            <span class="text-ink-muted">Наше предложение</span>
            <span class="partner-floor-sum nums" data-value-floor-target="result"></span>
        </div>
    @endif

    @if (\App\Offers\Binding::applies($offer) && ! $bindingByTerm)
        <div class="fields fields-page">
            <x-ui.field name="binding_until" label="Срок обязывающего" type="datetime-local" default-time="23:59"
                :value="old('binding_until', $offer->binding_until?->format('Y-m-d\TH:i'))"/>
        </div>
    @endif

    {{-- «Сохранить» — всё на месте; «Отправить» — сохранить и отдать нам (дальше следующая), только с оценочной. --}}
    <div class="flex flex-col gap-2 max-md:hidden">
        <button type="submit" form="partner-offer" name="then" value="send" class="btn btn-accent w-full" data-value-floor-target="button" hidden><span data-value-floor-target="label">Отправить</span></button>
        <button type="submit" form="partner-offer" class="btn btn-quiet w-full">Сохранить</button>
    </div>
</section>

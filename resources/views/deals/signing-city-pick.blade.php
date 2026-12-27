{{-- Выбор города подписания: вопрос, чипы, «Другой город…», что значит выбранный (`x-deal.signing-city`). --}}
<p class="signing-city-q">
    @if ($step)<span @class(['signing-city-num', 'is-done' => $chosen])>@if ($chosen)<x-ui.icon name="selected" class="size-3.5"/>@else{{ $step }}@endif</span>@endif
    <span>Где будет подписание договора?@unless ($chosen)<x-ui.req/>@endunless</span>
</p>
<div class="signing-city-chips">
    @foreach ($chips as $c)
        <form method="post" action="{{ $action }}" class="contents" data-turbo-frame="_top">
            @csrf<input type="hidden" name="settlement_id" value="{{ $c['id'] }}"><input type="hidden" name="back" value="{{ request()->getRequestUri() }}#money">@if ($pay ?? false)<input type="hidden" name="pay" value="1">@endif
            <button type="submit" @class(['signing-city-chip', 'is-on' => $chosen?->id === $c['id']])>{{ $c['name'] }}@if ($c['note'])<small>{{ $c['note'] }}</small>@endif</button>
        </form>
    @endforeach
    <div class="contents" data-controller="sheet">
        <button type="button" class="signing-city-chip" data-action="sheet#open">Другой город…</button>
        <x-ui.sheet :id="$sheet" title="Город подписания">
            <form method="post" action="{{ $action }}" class="flex flex-col gap-4" data-turbo-frame="_top">
                @csrf<input type="hidden" name="back" value="{{ request()->getRequestUri() }}#money">@if ($pay ?? false)<input type="hidden" name="pay" value="1">@endif
                <div class="fields"><x-ui.combobox name="settlement_id" label="Город" :url="$search" :id="$sheet.'-q'" placeholder="Поиск по названию" required :old="false"/></div>
                <x-ui.sheet-foot type="submit">Выбрать</x-ui.sheet-foot>
            </form>
        </x-ui.sheet>
    </div>
</div>
@if ($chosen)
    <p class="signing-city-means">
        <x-ui.icon :name="$deal->signsByAppointment() ? 'date' : 'wait'" class="size-4 shrink-0"/>
        <span>{{ \App\Offers\Signing::cityMeans($deal) }}</span>
    </p>
@endif
@error('settlement_id')<p class="field-error">{{ $message }}</p>@enderror

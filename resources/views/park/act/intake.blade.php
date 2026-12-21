{{-- Шаг «Приём»: марка и модель, если письмо их не дало, парковка, место, когда, ставка, ключи, документы, фото при приёме
     (`steps/intake`). Внизу «Принять и сформировать письмо» (дальше письмо вендору в этом же окне) и тихое «Принять без
     письма» (акт приёма ждёт задачей); вендору без отчётов — одна «Принять». Заявки нет — её заводит `intakeCar`.
     Собственник заполнил анкету (21.12.2026) — сверху «Сканировать QR» (тот же `qr_release_controller`, проверка с
     `kind=intake`), кнопки приёма встают, когда код подошёл; «Принять без QR» — серым ниже, всегда (владелец: «принять без QR
     тоже оставить»). --}}
@php $qr = (bool) ($intakePass ?? null); @endphp
<x-park.act-frame title="Приём" :vehicle="$vehicle" :self="$self">
    <form method="post" action="/cars/{{ $vehicle->id }}/intake" class="act-fill" @if ($qr) data-controller="qr-release" data-qr-release-check-url-value="/cars/{{ $vehicle->id }}/pass-check?kind=intake" data-qr-release-preset-value="{{ $scannedPass }}" @endif>
        @csrf
        @if ($advance)<input type="hidden" name="advance" value="1">@endif
        @if ($qr)
            <input type="hidden" name="pass" data-qr-release-target="pass">
            <div class="list mt-3">
                <div class="row justify-between gap-3">
                    <span class="min-w-0"><span class="block truncate">{{ $intakePass->bringer() }}</span><span class="block text-sm text-ink-muted">{{ implode(', ', array_filter([$intakePass->driver_name ? 'водитель' : 'собственник', ($w = $intakePass->whenLabel('j M')) ? 'привезёт '.$w : null])) }}</span></span>
                    <x-ui.tel :value="$intakePass->driver_phone ?: $intakePass->phone" class="shrink-0 text-sm"/>
                </div>
            </div>
            <button type="button" class="qr-scan-tile mt-3" data-qr-release-target="scan" data-action="qr-release#open"><span class="qr-scan-tile-icon"><x-ui.icon name="qr" class="size-6"/></span>Сканировать QR</button>
            <div data-qr-release-target="result" hidden></div>
            @error('pass')<p class="field-error mt-2">{{ $message }}</p>@enderror
        @endif
        @if ($gaps)
            <input type="hidden" name="vehicle_form" value="1">
            <div class="grid grid-cols-2 gap-3">
                <x-cars.brand-model :brand-id="old('brand_id', $vehicle->brand_id)" :brand-text="$vehicle->brand?->name" :model-id="old('model_id', $vehicle->model_id)" :model-text="$vehicle->model?->name" required/>
            </div>
        @endif
        @include('park.vehicles.steps.intake', ['footSubmit' => true])
        <div class="sheet-foot flex flex-col items-center gap-1">
            @if ($letter)
                <button type="submit" name="then" value="letter" class="btn btn-accent w-full" @if ($qr) data-qr-release-target="submit" hidden @endif>Принять и сформировать письмо</button>
                <button type="submit" name="then" value="none" class="act-quiet" @if ($qr) data-qr-release-target="submit" hidden @endif>Принять без письма</button>
            @else
                <button type="submit" class="btn btn-accent w-full" @if ($qr) data-qr-release-target="submit" hidden @endif>Принять</button>
            @endif
            {{-- Без QR: код ещё не сканировали — приём идёт без пропуска, пропуск гаснет приёмом. --}}
            @if ($qr)<button type="submit" name="then" value="{{ $letter ? 'letter' : 'none' }}" class="act-quiet" data-qr-release-target="without" data-action="qr-release#without">Принять без QR</button>@endif
        </div>
    </form>
</x-park.act-frame>

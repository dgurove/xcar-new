{{-- Шаг «Анкета собственника» (сдача по QR, 21.12.2026): кто привезёт и когда, собственник с телефоном и почтой, запрос
     страховой (открывает письма); под ними «Страховая подтвердила» и «Не тот человек» — то же, что у покупателя, но приём
     подтверждения не ждёт. «Не тот человек» гасит пропуск и сам шлёт страховой новую ссылку. Формы — в show.blade.php. --}}
@if ($intakePass ?? null)
    @php $p = $intakePass; @endphp
    <div class="list mt-2">
        @if ($p->driver_name)
            <div class="row justify-between gap-3">
                <span class="min-w-0"><span class="block">{{ $p->driver_name }}</span><span class="block text-sm text-ink-muted">водитель{{ ($w = $p->whenLabel()) ? ', привезёт '.$w : '' }}</span></span>
                @if ($p->driver_phone)<x-ui.tel :value="$p->driver_phone" class="shrink-0"/>@endif
            </div>
        @endif
        <div class="row justify-between gap-3">
            <span class="min-w-0"><span class="block">{{ $p->name }}</span><span class="block text-sm text-ink-muted">собственник{{ ! $p->driver_name && ($w = $p->whenLabel()) ? ', привезёт '.$w : '' }}</span></span>
            <x-ui.tel :value="$p->phone" class="shrink-0"/>
        </div>
        @if ($p->email)<div class="row"><x-ui.email :value="$p->email" class="min-w-0 truncate"/></div>@endif
        @if ($p->requestMessage)
            <button type="button" class="row justify-between w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/cars/{{ $vehicle->id }}/letters">
                <span>Письмо страховой</span>
                <span class="flex shrink-0 items-center gap-1 text-sm text-ink-muted">{{ \App\Support\Ago::html($p->requestMessage->date_at, true, words: false) }}<x-ui.icon name="next" class="size-4"/></span>
            </button>
        @endif
    </div>
    @if (($handles ?? $canManage) && $p->isLive())
        <div class="mt-3 flex flex-col gap-1">
            @unless ($p->isConfirmed())
                <button type="submit" form="owner-confirm-form" class="btn btn-s btn-quiet w-full" data-turbo-confirm="Страховая подтвердила анкету {{ $p->name }}?">Страховая подтвердила</button>
            @endunless
            <button type="button" class="btn btn-s btn-ghost self-center text-danger" data-controller="emit" data-action="emit#send" data-emit-event-param="owner-reject:open">Не тот человек</button>
        </div>
    @endif
@endif

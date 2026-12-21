{{-- QR-код: обложка с фото ТС, лист с билетом (`x-pickup.ticket`: дата одна сверху с «Изменить»), куда ехать (`x-pickup.yard`:
     адрес как в картах, «Скопировать», «Маршрут в картах») и базовые действия строками — «Поделиться», «Отправить на почту»
     (21.12.2026, правки владельца по снимкам: «Отправить водителю» → «Поделиться», как в нормальных приложениях). Это же видит
     человек сразу после анкеты — можно сделать снимок экрана. QR у неподтверждённого покупателя не глушится: страховая может
     подтвердить устно прямо на стоянке. По ссылке без анкеты (`deal`: сделка XCAR, «Поделиться») — без «Изменить» и почты.
     `?maps=1` (кнопка письма) — шторка карт открыта сразу. --}}
@php
    $intake = $pass->isIntake();
    $own = $pass->isLive() && ! ($deal ?? false) && $path;
    $share = $pass->isLive() ? \App\Support\Surface::Site->url('/pass/'.$pass->code) : null;
@endphp
<x-pickup.layout :title="$intake ? 'QR-код для въезда на стоянку' : 'QR-код для получения ТС'" :photo="$photo" :name="$vehicle->titleWithYear()">
    <x-pickup.ticket :pass="$pass" :qr="$qr" :edit="$own ? $path.'?edit=1' : null"/>
    {{-- Подсказка — та же, что в письме (`emails/pass`). --}}
    @if ($pass->isLive())<p class="pickup-tip">{{ $intake ? 'QR-код нужно показать сотруднику стоянки на въезде' : (! $pass->isDeal() && ! $pass->isConfirmed() ? 'QR-код заработает после подтверждения страховой, об этом придёт письмо' : 'QR-код нужно показать сотруднику стоянки') }}</p>@endif
    <div class="list mt-4">
        <x-pickup.yard :yard="$vehicle->destination()" :open="request()->boolean('maps')"/>
        @if ($share)
            <button type="button" class="row w-full gap-3 text-left" data-controller="copy" data-copy-text-value="{{ $share }}" data-copy-title-value="{{ $vehicle->titleWithYear() }}" data-copy-done-value="Ссылка скопирована" data-action="copy#share">
                <x-ui.icon name="share" class="size-6 shrink-0 text-accent-text"/><span class="min-w-0 flex-1">Поделиться</span>
            </button>
        @endif
        @if ($own)
            {{-- «Отправить на почту» — шторкой (21.12.2026, владелец): на почту из анкеты или на другую — вдруг ещё кому-то. --}}
            <div class="contents" data-controller="sheet">
                <button type="button" class="row w-full gap-3 text-left" data-action="sheet#open"><x-ui.icon name="mail" class="size-6 shrink-0 text-accent-text"/><span class="min-w-0 flex-1">Отправить на почту</span></button>
                <x-ui.sheet id="pass-mail" title="Отправить на почту">
                    {{-- Слово «почта» — один раз, в заголовке (владелец: «сколько раз нужно написать „Почта“?»): вторая строка —
                         само поле с подсказкой «Другой адрес», нажатие в него отмечает строку. --}}
                    <form method="post" action="{{ $path }}/resend" class="pass-mail" novalidate data-ready>
                        @csrf
                        <div class="list">
                            <label class="row row-check"><span class="min-w-0 flex-1 truncate">{{ $pass->email }}</span><span class="check"><input type="radio" name="to" value="same" @checked(old('to', 'same') === 'same')></span></label>
                            <label class="row row-check pass-mail-other">
                                <span class="min-w-0 flex-1">
                                    <input name="email" type="email" inputmode="email" autocapitalize="none" spellcheck="false" autocomplete="email" class="form-row-input" value="{{ old('email') }}" placeholder="Другой адрес"
                                        data-required-when="to=other" data-rule="email" data-pick="to=other" @if ($errors->has('email')) autofocus @endif>
                                    {{-- «Отправить» неактивна, пока выбран «Другой адрес» и он не похож на адрес (`data-ready`); текст — только от сервера. --}}
                                    @if ($errors->has('email') && filled(old('email')))<span class="form-row-error block">{{ $errors->first('email') }}</span>@endif
                                </span>
                                <span class="check"><input type="radio" name="to" value="other" @checked(old('to') === 'other')></span>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-accent pickup-next mt-5">Отправить</button>
                    </form>
                </x-ui.sheet>
            </div>
        @endif
    </div>
</x-pickup.layout>

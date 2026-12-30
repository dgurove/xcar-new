{{-- Окно неразобранных писем владельцу (30.12.2026, «окно, которое не закрыть, пока письмо не разберут»): до двух часов открывается
     кнопкой шапки, дальше само на любом экране и без закрытия (`Unhandled::state`). Где письмо как раз заводят (`Unhandled::here`),
     не мешает. Состояние меняет `/live/badges`, список внутри — фрейм `x-mail.unhandled-frame`. --}}
@php
    use App\Mail\Unhandled;
    $state = Unhandled::here(request()) ? 'here' : Unhandled::state(Unhandled::items(auth()->user()));
    $locked = $state === 'locked';
@endphp
<div class="contents" data-unhandled="{{ $state }}" @if ($state !== 'none') data-controller="sheet" data-action="unhandled:open@window->sheet#open" @endif>
    @if ($state !== 'none')
        <x-ui.sheet id="unhandled-sheet" title="Письма без ТС" wide :locked="$locked" :open="$locked"><x-mail.unhandled-frame/></x-ui.sheet>
    @endif
</div>

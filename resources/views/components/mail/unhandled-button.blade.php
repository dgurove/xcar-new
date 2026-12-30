{{-- Кнопка шапки «Неразобранные письма» (30.12.2026, `Mail\Unhandled`): красная, как «Горит» (`x-alarm.button`), с числом; нечего
     разбирать — скрыта. Открывает окно `x-mail.unhandled`. Её подменяет `/live/badges` (`data-letters-button`). --}}
@props(['wide' => false])
@php $count = count(\App\Mail\Unhandled::items(auth()->user())); @endphp
<button type="button" class="{{ $wide ? 'header-btn header-btn-square header-h min-w-[1.875rem]' : 'header-btn header-sq' }} relative alarm-btn" data-letters-button="{{ $wide ? 'wide' : 'phone' }}"
    data-controller="emit" data-action="emit#send" data-emit-event-param="unhandled:open" aria-label="Не разобрано писем {{ $count }}" title="Письма без ТС" @unless ($count) hidden @endunless>
    <x-ui.icon name="mail" class="{{ $wide ? 'size-4' : 'size-[18px]' }}"/><span class="badge alarm-badge">{{ $count > 99 ? '99+' : $count }}</span>
</button>

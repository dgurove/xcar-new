{{-- «Назад» в шапке чата: к списку, а если пришли из него — шагом истории (`back_controller`). Шевроном без серого квадрата,
     как в iOS (05.12.2026, владелец; до того — квадрат `header-btn header-sq` шапки оболочки), на месте «‹» шапки. --}}
@props(['href'])
<a href="{{ $href }}" class="chat-back" aria-label="Назад" title="Назад" data-controller="back" data-action="back#go" data-turbo-action="replace"><x-ui.icon name="chevron-left" class="size-6"/></a>

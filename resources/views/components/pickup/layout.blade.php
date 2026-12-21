{{-- Страницы человека со стороны (анкета, QR-код, скан, оплата): свой экран без шапки и подвала, узкая колонка на фоне
     страницы. Не карточка входа: это сервис, а не форма логина. home=false — знак не ведёт на сайт (оплата по ссылке).
     `photo` — обложка, как страница в App Store (21.12.2026, владелец выбрал «А» по макету
     `notes/mockups/park-qr-steps-v3-2026-12-21.html`, «поменьше места фотке, центральная часть видна»): фото ТС во всю ширину
     от верха экрана фиксированной высоты, название белым по затемнению, страница листом наезжает на фото; без фото — знак
     сверху и название заголовком. На шагах анкеты после первого обложки нет (`html.pickup-later`, `stepper_controller`). --}}
@props(['title', 'home' => true, 'photo' => null, 'name' => null, 'ownNav' => false])
<x-ui.layout :title="$title" class="pickup-page">
    @if ($photo)
        <div class="pickup-hero" style="--hero: url('{{ $photo }}')">
            <img src="/images/xcar-white.svg" alt="XCAR" width="180" height="45" class="pickup-hero-logo">
            @if ($name)<div class="pickup-hero-name">{{ $name }}</div>@endif
        </div>
    @endif
    <main @class(['pickup-main', 'pickup-main--hero' => $photo])>
        {{-- Анкета по шагам ставит свою строку (`ownNav`: «‹» и «2 из 4» внутри формы), остальным — знак строкой `x-pickup.nav`. --}}
        @unless ($ownNav)<x-pickup.nav :home="$home"/>@endunless
        @if (! $photo && $name)<div class="pickup-name">{{ $name }}</div>@endif
        {{ $slot }}
    </main>
    <x-ui.toasts/>
</x-ui.layout>

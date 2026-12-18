{{-- Главный экран iPhone с XCAR — кусок настоящего главного экрана iOS 26 (18.12.2026, владелец: «вместо большой иконки скрин
     приложения на главном экране», затем «нормально, полноценно, красиво, а не нейрослоп», как сцена Telegram в его шторке): обои —
     присланные владельцем (`public/images/push/home-light|dark.webp`), две строки значков по сетке iPhone, чужие приложения —
     прозрачными плитками iOS 26 с подписью-силуэтом, XCAR — своим значком со счётчиком (часов, дока и «Поиска» нет: это середина
     экрана, а «Поиск» владелец снял — «зачем там поиск»). Только картинка (aria-hidden). --}}
@props(['surface'])
<div class="pu-home" aria-hidden="true">
    <div class="pu-home-grid">
        @foreach (range(1, 8) as $i)
            @if ($i === 6)
                <span class="pu-home-app is-ours"><img src="/pwa/{{ $surface->value }}/icon-192.png" alt=""><em>3</em><b>{{ $surface->label() }}</b></span>
            @else
                <span class="pu-home-app"><i></i><b style="--w: {{ [1 => 70, 2 => 52, 3 => 62, 4 => 46, 5 => 58, 7 => 66, 8 => 50][$i] }}"></b></span>
            @endif
        @endforeach
    </div>
</div>

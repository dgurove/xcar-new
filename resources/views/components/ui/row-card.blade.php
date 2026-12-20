{{-- Карточка строки списка (во фрейме detail, x-ui.detail), сверху вниз: полоса (ручка листа на телефоне, кнопки
     слева стрелки по строкам и «3 из 20», справа кнопки строки tools («Поделиться»), «Открыть страницу», «Закрыть»), лента фото (тап — во весь экран), название с
     метками и ценой справа (aside), характеристики строкой текста, ряд действий (actions: главное лаймовое + чипы; без него —
     «Открыть»), дальше тело — формы, характеристики, описание. Ответ после формы несёт потоки Turbo: тост из flash,
     «следующий без цены» (session detail-advance). Строки списка карточка не рисует никогда (27.10.2026): её перечитывает
     сам список (`live.js` refreshOwn → patch, тот же вид с X-Live-Rows) — иначе строка менялась на чужую раскладку.
     photo — одно фото вместо ленты (старые карточки); :photo="false" — без кадра вовсе (ветка почты).
     media — свой ряд кадров вместо ленты (карточка предложения CRM: кадры правят прямо тут).
     foot — подвал под телом, вне прокрутки («Сохранить изменения» формы карточки — всегда на экране).
     Поток letters (session letters) — окно писем с черновиком письма вендору после «Принять».
     line — фраза положения под метками (город, где ТС, сроки), куски — элементами, запятые ставит CSS.
     blank=false — нет фото, нет и ленты (без серой заглушки с машинкой: парковка, 10.10.2026).
     status — состояние словом посередине полосы (парковка, логистика).
     head=false — без шапки с названием и метками: тело рисует свою (карточки «Оплат»: сумма крупно по центру).
     lead — перед названием (значок типа ТС `x-ui.cat-icon`), badge — за ним (`x-car.title-marks`).
     menu — кнопка «⋯» справа в строке названия (окно машины CRM, 12.11.2026, владелец: в полосе было тесно, этап в три
     строки); stack — шапка всегда в две строки: название с меню, под ним aside во всю ширину (цена слева, срок справа). --}}
@props(['offer' => null, 'status' => null, 'badge' => null, 'head' => true, 'href' => null, 'title', 'photos' => null, 'photo' => null, 'marks' => null, 'facts' => [], 'line' => null, 'aside' => null, 'actions' => null, 'action' => 'Открыть', 'tools' => null, 'media' => null, 'foot' => null, 'blank' => true, 'menu' => null, 'stack' => false])
<div class="detail-bar detail-bar--sides" data-action="pointerdown->detail#grab">
    <span class="detail-handle" aria-hidden="true"></span>
    {{-- Стрелки — уже остальных кнопок полосы (12.11.2026, владелец: «1 из / 1» переносилось — места не хватало). --}}
    {{-- Состояние — посередине полосы (09.11.2026, владелец: «бесит, что статус после наименования пишется и из-за этого
         он то там, то там скачет»): слот status, место у него одно в любой карточке. Ровно посередине окна, сколько бы кнопок
         ни было справа (11.12.2026, владелец по окну «Оплат»: «статус по середине шапки, а не смещённо»): стрелки со счётчиком и
         кнопки — двумя равными колонками по краям (`.detail-side`), состояние — между ними. --}}
    {{-- Кнопки полосы — в плашках, как панель iOS 26 (20.12.2026, владелец: «по HIG надо было в плашки, как у кнопок, а не просто
         свободно»): «˄ ˅» одной капсулой, инструменты окна с «Открыть страницу» — второй, «×» — кружком (`.bar-group`, `.bar-solo`). --}}
    <div class="detail-side">
        <span class="bar-group">
            <button type="button" class="bar-btn bar-btn-s" data-action="detail#prev" aria-label="Предыдущая"><x-ui.icon name="up"/></button>
            <button type="button" class="bar-btn bar-btn-s" data-action="detail#next" aria-label="Следующая"><x-ui.icon name="down"/></button>
        </span>
        <span class="detail-count nums" data-detail-target="count"></span>
    </div>
    {{-- Состояния в полосе больше нет (14.12.2026, владелец: «давай вообще уберём из шапки окна этот статус везде полностью» —
         «В гараж: подтверждение покупки» переносилось в две строки, а этап и так виден в «Ходе сделки» и сведениях окна). Пустая
         середина держит раскладку: стрелки и кнопки — по краям. --}}
    <span class="detail-status"></span>
    <div class="detail-side detail-side--end">
        <span class="bar-group bar-group--tools"><span id="detail-tools" class="contents">{{ $tools }}</span>@if ($href)<a class="bar-btn" href="{{ $href }}" data-turbo-frame="_top" aria-label="Открыть страницу"><x-ui.icon name="fullscreen"/></a>@endif</span>
        <a class="bar-btn bar-solo" href="{{ \App\Support\Detail::close() }}" data-turbo-frame="detail" data-turbo-prefetch="false" data-detail-target="close" data-action="detail#close:prevent" aria-label="Закрыть"><x-ui.icon name="close"/></a>
    </div>
</div>
<div class="detail-body">
@if ($photos !== null || $media)
    @if ($media){{ $media }}@elseif ($blank || ($photos && $photos->isNotEmpty()))<x-offer.gallery :photos="$photos" :alt="$title" strip :offer="$offer"/>@endif
    {{-- Шапка с лентой: название, справа цена, под названием метки; на телефоне цена — своей строкой под названием,
         метки — во всю ширину рядом (узкая колонка рядом с ценой ставила их столбиком). --}}
    <div @class(['detail-head mt-3', 'detail-head--stack' => $stack])>
        {{-- Название — копируется нажатием (09.11.2026, владелец); страницу открывает значок в полосе. --}}
        <div class="detail-title block t-title3"><span class="line-clamp-2">@isset($lead){{ $lead }} @endisset<x-ui.copy-text>{{ $title }}</x-ui.copy-text>{{ $badge ?? '' }}</span></div>
        @if ($menu && trim($menu) !== '')<div class="detail-menu">{{ $menu }}</div>@endif
        @if ($aside && trim($aside) !== '')<div class="detail-aside">{{ $aside }}</div>@endif
        {{-- Метки — чипами (коды, состояние); характеристики (пробег, коробка, привод) — строкой текста под ними: разное
             по смыслу — разным видом (владелец 10.10.2026: «одно к машине относится, другое к фактам»). --}}
        @if ($marks && trim($marks) !== '')<div class="detail-marks marks-row flex flex-wrap items-center gap-1.5">{{ $marks }}</div>@endif
        {{-- line — где и сколько осталось фразой («Москва, у нас, приём ещё 2 д»): куски через запятую ставит CSS. --}}
        @if ($line && trim($line) !== '')<div class="detail-line">{{ $line }}</div>@endif
        @if ($facts = array_filter($facts))<p class="detail-facts text-sm text-ink-muted">{{ implode(', ', $facts) }}</p>@endif
    </div>
@elseif ($head)
<div class="flex items-start gap-3">
    @if ($photo !== false)<a href="{{ $href }}" class="detail-photo">@if ($photo)<x-offer.photo :media="$photo" sizes="96px" eager/>@else<x-ui.car-blank/>@endif</a>@endif
    <div class="min-w-0 flex-1">
        <div class="block text-lg leading-snug"><span class="line-clamp-2">@isset($lead){{ $lead }} @endisset<x-ui.copy-text>{{ $title }}</x-ui.copy-text>{{ $badge ?? '' }}</span></div>
        @if ($marks && trim($marks) !== '')<div class="marks-row mt-1.5 max-sm:mt-0 flex flex-wrap items-center gap-1.5">{{ $marks }}</div>@endif
        @if ($line && trim($line) !== '')<div class="detail-line">{{ $line }}</div>@endif
    </div>
    {{-- Главное число справа — и у карточки с одним кадром (11.11.2026: у счёта парковки с кнопками остаток пропадал — aside
         стоял только рядом с запасной «Открыть»). --}}
    @if ($aside && trim($aside) !== '')<div class="shrink-0 text-right">{{ $aside }}</div>@endif
</div>
@endif
@if ($photos === null && ($facts = array_filter($facts)))<p class="mt-2 text-sm text-ink-muted">{{ implode(', ', $facts) }}</p>@endif
{{-- Пустой слот (черновик без кнопок) не рисует ряд: иначе над «Ценами» лишний отступ. --}}
@if ($actions && (! $actions instanceof \Illuminate\View\ComponentSlot || $actions->hasActualContent()))
    <div class="mt-3 flex flex-wrap items-center gap-2">{{ $actions }}</div>
@elseif ($action && $href)
    <div class="mt-3 flex items-center gap-3">
        <a href="{{ $href }}" class="btn btn-s btn-accent flex-1 whitespace-nowrap sm:flex-none">{{ $action }}</a>
    </div>
@endif
{{ $slot }}
@if (($errors ?? null)?->any())<p class="field-error mt-3">{{ $errors->first() }}</p>@endif
</div>
@if ($foot)<div class="detail-foot">{{ $foot }}</div>@endif
<x-ui.detail-streams/>

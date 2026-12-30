{{-- Шторка на <dialog>: снизу на телефоне, окно по центру от 640. Открывается
     кнопкой data-action="sheet#open" в том же data-controller="sheet" или
     сервером через open (ошибки своей формы открывают сами, см. ниже). wide — 42rem, tall — окно чтения
     (письма): на телефоне во весь экран с «‹» слева, от 640 — 48rem по центру, в высоту
     по содержимому до края экрана, прокрутка внутри; inflow — от 1024 стоит в потоке карточкой;
     bare — без строки заголовка с крестиком: закрывают свайпом, фоном и своей кнопкой (подключение Telegram);
     tools — кнопки в строке заголовка перед крестиком (окно писем: ✨ своего предмета);
     anchor — на ПК с мышью (от 1024, pointer: fine) не шторка с затемнением, а поповер у нажатой кнопки (чипы фильтра):
     страница видна, клик мимо и Esc закрывают; на телефоне — шторка как обычно (sheet_controller);
     center — окно по центру и на телефоне, без ручки и свайпа: короткий выбор из пары строк («Чьи реквизиты отправить», 12.12.2026,
     владелец: «не шторкой снизу, а нормальным окном»).
     locked — не закрыть, пока не сделано дело: без «×», Esc, фона, свайпа и «Назад» (неразобранные письма, 30.12.2026);
     Вид — iOS 26 по шторке «Apple Account» App Store (18.12.2026): без ручки, заголовок слева 20/600, «×» парящим кружком и на
     телефоне. Белая, строки и поля прямо на белом, без карточек (27.12.2026, владелец: «они белые по логике должны быть») — одно правило
     с блоками и окнами в kit/sheet.css. --}}
@props(['id', 'title' => null, 'open' => false, 'wide' => false, 'tall' => false, 'inflow' => false, 'bare' => false, 'tools' => null, 'anchor' => false, 'center' => false, 'locked' => false])
{{-- Ошибки проверки формы этой шторки (sheet.js кладёт в форму _sheet = id) — открыта сама, полей не перечислять. --}}
@php $open = $open || (($errors ?? null)?->any() && old('_sheet') === $id); @endphp
<dialog id="{{ $id }}" {{ $attributes->class(['sheet', 'sheet-wide' => $wide, 'sheet-tall' => $tall, 'sheet--inflow' => $inflow, 'sheet-center' => $center]) }} data-sheet-target="dialog" data-action="click->sheet#backdrop" @if ($anchor) data-sheet-anchor @endif @if ($locked) data-sheet-locked @endif @if ($open) data-sheet-open-value="true" @endif>
    @if (! $bare && ($title || !$inflow))
    <div class="sheet-bar mb-4 flex justify-between gap-3{{ $tall ? ' sheet-head items-start' : ' items-center' }}{{ $title || $tools ? '' : ' sheet-bar--bare' }}">
        @if ($tall)<button type="button" class="sheet-close sheet-back" data-action="sheet#close" aria-label="Назад"><x-ui.icon name="back" class="size-5"/></button>@endif
        {{-- Высокое окно: заголовок слева у «‹», даже когда крестик на телефоне спрятан и справа ничего нет; не режется — переносится,
             на телефоне начинается вровень с текстом окна (17.11.2026, владелец: тема писем целиком, «отступ неадекватный»). «‹» — вровень
             с письмом и плашкой снизу, без сдвига влево (18.12.2026, владелец: «отступ слева у содержания больше, чем у кнопок»). --}}
        @if ($title)<h2 @class(['sheet-h' => ! $tall, 'sheet-title min-w-0 flex-1' => $tall])>{{ $title }}</h2>@endif
        @if ($tools)<span class="ml-auto flex items-center gap-2">{{ $tools }}</span>@endif
        @unless ($locked)<button type="button" class="sheet-close{{ $tools ? '' : ' ml-auto' }}{{ $tall ? ' sheet-x' : '' }}" data-action="sheet#close" aria-label="Закрыть"><x-ui.icon name="close" bold class="size-5"/></button>@endunless
    </div>
    @endif
    {{ $slot }}
</dialog>

<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Рисует значок по смыслу (`Icon`): на странице — ссылкой на символ спрайта `/icons.svg` (кэш навсегда, адрес с версией),
 * в письмах и PDF — путь внутри `<svg>` (`$sprite` ложь: его ставит только веб-запрос, `ResolveSurface`, а PDF снимает).
 * Рисунки SF Symbols — в `IconGlyphs` (собирает `php artisan icons:build` из `resources/icons/sf-symbols.json`), виды транспорта — в `OWN`. Снаружи эти таблицы не зовут:
 * значок — только смыслом (`x-ui.icon`, `Icon`, в JS `lib/icon.js`).
 */
final class Icons
{
    /** Значки ссылкой на спрайт: веб-запрос в браузере (`ResolveSurface`); очереди, письма и PDF — нет. */
    public static bool $sprite = false;

    /** Свои рисунки — виды транспорта и «Чаты» как в Telegram (их в SF нет): поле и путь. */
    public const OWN = [
        // Виды транспорта — исключение из SF Symbols (20.12.2026, владелец: «для видов транспорта свои иконки, их нету в SF Symbols»):
        // силуэты Phosphor (MIT) как были с 14.12.2026, пути перенесены сюда, пакет больше не нужен. Прицеп — свой, в той же сетке.
        'car-profile' => ['box' => '0 0 256 256', 'd' => 'M240,112H211.31L168,68.69A15.86,15.86,0,0,0,156.69,64H44.28A16,16,0,0,0,31,71.12L1.34,115.56A8.07,8.07,0,0,0,0,120v48a16,16,0,0,0,16,16H33a32,32,0,0,0,62,0h66a32,32,0,0,0,62,0h17a16,16,0,0,0,16-16V128A16,16,0,0,0,240,112ZM44.28,80H156.69l32,32H23ZM64,192a16,16,0,1,1,16-16A16,16,0,0,1,64,192Zm128,0a16,16,0,1,1,16-16A16,16,0,0,1,192,192Zm48-24H223a32,32,0,0,0-62,0H95a32,32,0,0,0-62,0H16V128H240Z'],
        'car-profile-fill' => ['box' => '0 0 256 256', 'd' => 'M240,112H211.31L168,68.69A15.86,15.86,0,0,0,156.69,64H44.28A16,16,0,0,0,31,71.12L1.34,115.56A8.07,8.07,0,0,0,0,120v48a16,16,0,0,0,16,16H33a32,32,0,0,0,62,0h66a32,32,0,0,0,62,0h17a16,16,0,0,0,16-16V128A16,16,0,0,0,240,112ZM44.28,80H156.69l32,32H23ZM64,192a16,16,0,1,1,16-16A16,16,0,0,1,64,192Zm128,0a16,16,0,1,1,16-16A16,16,0,0,1,192,192Z'],
        'truck-fill' => ['box' => '0 0 256 256', 'd' => 'M255.43,117l-14-35A15.93,15.93,0,0,0,226.58,72H192V64a8,8,0,0,0-8-8H32A16,16,0,0,0,16,72V184a16,16,0,0,0,16,16H49a32,32,0,0,0,62,0h50a32,32,0,0,0,62,0h17a16,16,0,0,0,16-16V120A8.13,8.13,0,0,0,255.43,117ZM80,208a16,16,0,1,1,16-16A16,16,0,0,1,80,208ZM32,136V72H176v64Zm160,72a16,16,0,1,1,16-16A16,16,0,0,1,192,208Zm0-96V88h34.58l9.6,24Z'],
        'van-fill' => ['box' => '0 0 256 256', 'd' => 'M254.07,106.79,208.53,53.73A16,16,0,0,0,196.26,48H32A16,16,0,0,0,16,64V176a16,16,0,0,0,16,16H49a32,32,0,0,0,62,0h50a32,32,0,0,0,62,0h17a16,16,0,0,0,16-16V112A8,8,0,0,0,254.07,106.79ZM32,104V64H88v40Zm48,96a16,16,0,1,1,16-16A16,16,0,0,1,80,200Zm80-96H104V64h56Zm32,96a16,16,0,1,1,16-16A16,16,0,0,1,192,200Zm-16-96V64h20.26l34.33,40Z'],
        'truck-trailer-fill' => ['box' => '0 0 256 256', 'd' => 'M224,96.8V96a56.06,56.06,0,0,0-56-56h-8a16,16,0,0,0-16,16V176H128V72a8,8,0,0,0-8-8H16A16,16,0,0,0,0,80V184a32,32,0,0,0,56,21.13A32,32,0,0,0,111,192h82a32,32,0,0,0,63-8V136A40.07,40.07,0,0,0,224,96.8ZM32,200a16,16,0,1,1,16-16A16,16,0,0,1,32,200Zm48,0a16,16,0,1,1,16-16A16,16,0,0,1,80,200Zm144,0a16,16,0,1,1,16-16A16,16,0,0,1,224,200Z'],
        'bulldozer-fill' => ['box' => '0 0 256 256', 'd' => 'M248,200h-8a8,8,0,0,1-8-8V160a8,8,0,0,1,8-8h8a8,8,0,0,0,0-16h-8a24,24,0,0,0-24,24v8H199.2a40.1,40.1,0,0,0-33.71-31.61L129.44,49.85A16,16,0,0,0,114.67,40H24A16,16,0,0,0,8,56v96a40,40,0,0,0,32,64H160a40.07,40.07,0,0,0,39.2-32H216v8a24,24,0,0,0,24,24h8a8,8,0,0,0,0-16ZM64,56h50.67L148,136H64ZM24,56H48v80H40a39.72,39.72,0,0,0-16,3.35ZM160,184H40a8,8,0,0,1,0-16H160a8,8,0,0,1,0,16Z'],
        'motorcycle-fill' => ['box' => '0 0 256 256', 'd' => 'M216,120a41,41,0,0,0-6.6.55l-5.82-15.14A55.64,55.64,0,0,1,216,104a8,8,0,0,0,0-16H196.88L183.47,53.13A8,8,0,0,0,176,48H144a8,8,0,0,0,0,16h26.51l9.23,24H152c-18.5,0-33.5,4.31-43.37,12.46a16,16,0,0,1-16.76,2.07c-10.58-4.81-73.29-30.12-73.8-30.26a8,8,0,0,0-5,15.19S68.57,109.4,79.6,120.4A55.67,55.67,0,0,1,95.43,152H79.2a40,40,0,1,0,0,16h52.12a31.91,31.91,0,0,0,30.74-23.1,56,56,0,0,1,26.59-33.72l5.82,15.13A40,40,0,1,0,216,120ZM40,168H62.62a24,24,0,1,1,0-16H40a8,8,0,0,0,0,16Zm176,16a24,24,0,0,1-15.58-42.23l8.11,21.1a8,8,0,1,0,14.94-5.74L215.35,136l.65,0a24,24,0,0,1,0,48Z'],
        'question-mark-bold' => ['box' => '0 0 256 256', 'd' => 'M196,96c0,29.47-24.21,54.05-56,59.06V156a12,12,0,0,1-24,0V144a12,12,0,0,1,12-12c24.26,0,44-16.15,44-36s-19.74-36-44-36S84,76.15,84,96a12,12,0,0,1-24,0c0-33.08,30.5-60,68-60S196,62.92,196,96Zm-68,92a20,20,0,1,0,20,20A20,20,0,0,0,128,188Z'],
        // «Чаты» — два круглых пузыря, как вкладка «Чаты» Telegram (16.12.2026 владелец выбрал этот рисунок, 20.12.2026 вернул его вместо
        // SF: «в телеграме нижний тулбар красивее, мне такая иконка чатов больше нравится»; в SF такой пары нет). Прорезь между
        // пузырями вычтена в путь (маски в спрайте Safari не рисует); поле подогнано по глазу к ровному ряду таб-бара.
        'tg-chats' => ['box' => '-1.34 -1.44 26.48 26.48', 'd' => 'M0,9.6c0,-4.42 4.07,-8 9.1,-8c5.03,0 9.1,3.58 9.1,8c0,4.42 -4.07,8 -9.1,8c-0.19,0 -0.38,-0.01 -0.57,-0.02l-6.83,2.72l1.92,-4.31c-2.2,-1.46 -3.62,-3.78 -3.62,-6.39zM23.8,12.6c0,2.51 -1.38,4.74 -3.5,6.12l2.3,3.28l-6.67,-1.83c-0.24,0.02 -0.48,0.03 -0.73,0.03c-1.76,0 -3.4,-0.47 -4.77,-1.27c5.17,-0.59 9.17,-4.54 9.17,-9.33c0,-1.42 -0.35,-2.77 -0.98,-3.98c3.05,1.17 5.18,3.85 5.18,6.98z'],
        // «Аукцион» — судейский молоток с подставкой (28.12.2026, владелец: «иконка молоточка у аукциона неправильная»): в SF только столярный
        // `hammer`. Рисунок Fluent UI System Icons (MIT), вес как у соседних символов меню.
        'gavel' => ['box' => '0 0 32 32', 'd' => 'M18.78 3.63a3.5 3.5 0 0 0-5.35-.48L9.31 7.28a3.5 3.5 0 0 0 .67 5.47l2.96 1.78-9.95 9.76a3.35 3.35 0 1 0 4.71 4.76l9.85-9.85 1.75 2.9a3.5 3.5 0 0 0 5.4.75l4.08-3.84a3.5 3.5 0 0 0-.28-5.34l-5.64-4.28a1 1 0 0 1-.22-.22zm-3.93.94a1.5 1.5 0 0 1 2.29.2l.69.99-5.86 5.86-.96-.58a1.5 1.5 0 0 1-.29-2.35zm-1.11 8.1 5.25-5.24 2 2.88a3 3 0 0 0 .66.68l2.53 1.92-5.04 5.04-1.52-2.54a3 3 0 0 0-1.03-1.02zm6.46 7.05 5.59-5.6 1.5 1.14c.74.56.8 1.65.12 2.29l-4.08 3.84c-.7.66-1.83.5-2.32-.32zm-3.7-2.3L6.28 27.64a1.35 1.35 0 1 1-1.9-1.9l10.32-10.14.85.51a1 1 0 0 1 .34.34zM19 26a1 1 0 1 0 0 2h-2a1 1 0 1 0 0 2h11.33a1 1 0 1 0 0-2H26a1 1 0 1 0 0-2z'],
        'trailer' => ['box' => '0 0 256 256', 'd' => 'M56 56h168a16 16 0 0 1 16 16v96a16 16 0 0 1-16 16H150a30 30 0 0 0-60 0H56a16 16 0 0 1-16-16V72a16 16 0 0 1 16-16ZM16 144h24v16H16a8 8 0 0 1 0-16ZM120 172a26 26 0 1 1 0 52a26 26 0 1 1 0-52Z'],
    ];

    /** Смысл из имени: неизвестное — ошибка везде, кроме прода (там пустой значок и строка в логе). */
    public static function icon(Icon|string $name): ?Icon
    {
        if ($name instanceof Icon) {
            return $name;
        }
        $icon = Icon::tryFrom($name);
        if ($icon === null) {
            if (! app()->isProduction()) {
                throw new \InvalidArgumentException("Нет значка «{$name}»: значок — смыслом из App\\Support\\Icon");
            }
            static $logged = [];
            $logged[$name] ??= Log::warning('Нет значка', ['name' => $name]) ?? true;
        }

        return $icon;
    }

    /** Вес значка: `fill` или `bold`, если у смысла он есть, иначе свой. */
    public static function weight(Icon $icon, string $want = ''): string
    {
        return $want !== '' && in_array($want, $icon->weights(), true) ? $want : $icon->weight();
    }

    /** Толщина символа SF обводкой поверх контура (у выгрузки один вес, Regular), в единицах сетки 32 — как в админке dgurov.com. */
    public const STROKE = ['regular' => 0, 'medium' => 0.35, 'semibold' => 0.6, 'bold' => 0.9];

    /** Залитый вариант символа, когда `имя.fill` у SF нет. */
    private const FILLED = ['mappin.and.ellipse' => 'mappin.circle.fill'];

    /**
     * Поле символа SF: выгрузка вписывает каждый символ во всю сетку 32, поэтому поле шире сетки (32,5) — значок того же размера, что
     * прежний Phosphor в тех же 20 / 24 px; шире поля (нос стрелки) не режется, `.i` — overflow visible.
     */
    private const SF_FIELD = 32.5;

    /**
     * Мелкие символы — у Apple они ниже заглавной буквы, а выгрузка растянула их на всю сетку: шеврон, крестик, плюс, галка, стрелки.
     * Свой масштаб у смысла — `имя*0.7` в `Icon::glyph()`; у остальных — оптический размер `fit` (`scripts/sf-symbols.mjs`).
     */
    private const SMALL = ['chevron.right', 'chevron.left', 'chevron.up', 'chevron.down', 'chevron.up.chevron.down', 'xmark', 'plus',
        'checkmark', 'checkmark+checkmark@6', 'arrow.up', 'arrow.down', 'arrow.up.right', 'arrow.down.left', 'arrow.up.arrow.down',
        'arrow.left.arrow.right', 'arrow.left.and.right', 'arrow.up.left.and.arrow.down.right', 'line.3.horizontal'];

    /**
     * Символ SF, толщина и свой масштаб (null — оптический размер символа) для смысла в весе: `fill` — залитый `имя.fill` (у залитого по умолчанию — он сам), `bold` — тот же
     * символ полужирным (обводкой), свой вес символа — `имя:medium` в `Icon::glyph()`. Виды транспорта (`OWN`) — null.
     */
    public static function sf(Icon $icon, string $weight): ?array
    {
        [$spec, $scale] = explode('*', $icon->glyph()) + [1 => null];
        [$name, $base] = explode(':', $spec) + [1 => 'regular'];
        if (isset(self::OWN[$name])) {
            return null;
        }
        $scale = $scale !== null ? (float) $scale : (in_array($name, self::SMALL, true) ? 0.85 : null);
        if ($weight === 'fill' && ! str_ends_with($name, '.fill') && ! str_contains($name, '+')) {
            $name = self::FILLED[$name] ?? $name.'.fill';
        }
        if ($weight === 'bold') {
            $base = self::STROKE[$base] >= self::STROKE['semibold'] ? 'bold' : 'semibold';
        }

        return [$name, $base, $scale];
    }

    /**
     * Рисунок значка в нужном весе: id символа, поле, разметка внутри `<svg>`, разметка ли целиком (всегда нет: спрайт).
     * В спрайте (`$sprite`) толщина — из `--i-wt` кнопки, не тоньше своей (20.12.2026, владелец: «иконки в кнопках абсолютно
     * поехавшие»): дверь кнопки-значка ставит вес, как у Apple в панелях (`kit/buttons.css`, «Значок в кнопке»), явный `bold` остаётся.
     */
    public static function shape(Icon $icon, string $weight, bool $sprite = false): array
    {
        $sf = self::sf($icon, $weight);
        if ($sf === null) {
            $glyph = $icon->glyph();

            return ['i-'.$glyph, self::OWN[$glyph]['box'], '<path d="'.self::OWN[$glyph]['d'].'"/>', false];
        }
        [$name, $stroke, $scale] = $sf;
        // путь и оптический размер символа (`fit` в кэше; у залитого — свой); без своего масштаба — он
        [$d, $fit] = (array) (IconGlyphs::ALL[$name] ?? ['', 1]) + [1 => 1];
        $scale ??= ((float) $fit ?: 1);
        // обводка в единицах сетки: у уменьшенного символа толще, чтобы на экране толщина была та же
        $w = round(self::STROKE[$stroke] / $scale, 2);
        $id = 'i-'.preg_replace('/[^a-z0-9]+/', '-', $name).($w ? '-'.$stroke : '').($scale != 1 ? '-s'.round($scale * 100) : '');
        $side = round(self::SF_FIELD / $scale, 2);
        $box = round(16 - $side / 2, 2).' '.round(16 - $side / 2, 2).' '.$side.' '.$side;

        if ($sprite && $d !== '') {
            // мелкий символ (крестик, шеврон, галка) в кнопке — на ступень плотнее: `--i-wt2` двери, иначе её `--i-wt`
            $want = in_array(explode('+', $name)[0], self::SMALL, true) ? 'var(--i-wt2,var(--i-wt,0))' : 'var(--i-wt,0)';
            $style = 'stroke:var(--i-sk,'.($w ? 'currentColor' : 'none').');stroke-linejoin:round;stroke-width:calc(max('.$want.','.self::STROKE[$stroke].')/'.round($scale, 4).')';

            return [$id, $box, '<path style="'.$style.'" d="'.$d.'"/>', false];
        }

        return [$id, $box, $d === '' ? '' : '<path'.($w ? ' stroke="currentColor" stroke-width="'.$w.'" stroke-linejoin="round"' : '').' d="'.$d.'"/>', false];
    }

    /**
     * Поле `<svg>` вокруг `<use>` символа — от нуля, той же стороны (20.12.2026, владелец: «иконки смещённые»): `<use>` кладёт
     * символ с его полем от точки 0,0, и поле символа с отрицательным началом (SF: `-3.12 -3.12 38.24 38.24`), повторённое у `<svg>`,
     * сдвигало рисунок на это начало — крестик и шевроны на 2 px вправо-вниз, «⋯» на 1,8 влево-вверх. Разметка внутри (`inline`,
     * письма, PDF) — с полем символа как есть.
     */
    public static function useBox(string $box): string
    {
        [, , $w, $h] = array_map('floatval', preg_split('/[\s,]+/', trim($box)));

        return '0 0 '.$w.' '.$h;
    }

    /** Адрес спрайта с версией: поменяли значки — новый адрес. */
    public static function url(): string
    {
        static $url;

        return $url ??= '/icons.svg?v='.substr(md5(self::sprite()), 0, 8);
    }

    /**
     * Значок — `<svg>`: ссылкой на символ спрайта (краска — классом `.i`, `base/reset.css`) или разметкой внутри с краской
     * атрибутом (письма, PDF). Неизвестный смысл на проде — пустой `<svg>`.
     */
    public static function svg(Icon|string $name, string|bool $weight = '', string $class = '', string $attributes = ''): string
    {
        $icon = self::icon($name);
        $attributes = trim($attributes);
        $tail = ' aria-hidden="true"'.($attributes ? ' '.$attributes : '');
        if ($icon === null) {
            return '<svg viewBox="0 0 256 256"'.($class !== '' ? ' class="'.e($class).'"' : '').$tail.'></svg>';
        }
        [$id, $box, $inner, $inline] = self::shape($icon, self::weight($icon, $weight === true ? 'fill' : (string) $weight));
        if (self::$sprite && ! $inline) {
            return '<svg viewBox="'.self::useBox($box).'" class="'.trim('i '.$class).'"'.$tail.'><use href="'.self::url().'#'.$id.'"/></svg>';
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="'.$box.'" fill="currentColor"'.($class !== '' ? ' class="'.e($class).'"' : '').$tail.'>'.$inner.'</svg>';
    }

    /** Значок разметкой внутри `<svg>`, даже на странице: для отдельного документа (письмо во фрейме), где спрайта и `.i` нет. */
    public static function inline(Icon|string $name, string $weight = '', string $class = '', string $attributes = ''): string
    {
        [$sprite, self::$sprite] = [self::$sprite, false];
        try {
            return self::svg($name, $weight, $class, $attributes);
        } finally {
            self::$sprite = $sprite;
        }
    }

    /** Все символы одним файлом — `/icons.svg`: каждый смысл во всех своих весах, общий рисунок — один раз. */
    public static function sprite(): string
    {
        static $svg;
        if ($svg !== null) {
            return $svg;
        }
        $symbols = [];
        foreach (Icon::cases() as $icon) {
            foreach ($icon->weights() as $weight) {
                [$id, $box, $inner, $inline] = self::shape($icon, $weight, true);
                if (! $inline && $inner !== '') {
                    $symbols[$id] = '<symbol id="'.$id.'" viewBox="'.$box.'">'.$inner.'</symbol>';
                }
            }
        }

        return $svg = '<svg xmlns="http://www.w3.org/2000/svg">'.implode('', $symbols).'</svg>';
    }

    /** Значок картинкой `data:` для CSS (`icons:build` → `resources/css/base/icons.css`): чёрный — для `mask`, свой цвет — для фона. */
    public static function dataUri(Icon $icon, string $weight = '', string $color = 'black'): string
    {
        [, $box, $inner] = self::shape($icon, self::weight($icon, $weight));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="'.$box.'" fill="'.$color.'">'.str_replace('currentColor', $color, $inner).'</svg>';

        return 'url("data:image/svg+xml,'.rawurlencode($svg).'")';
    }
}

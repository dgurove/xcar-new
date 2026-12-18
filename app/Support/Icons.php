<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Рисует значок по смыслу (`Icon`): на странице — ссылкой на символ спрайта `/icons.svg` (кэш навсегда, адрес с версией),
 * в письмах и PDF — путь внутри `<svg>` (`$sprite` ложь: его ставит только веб-запрос, `ResolveSurface`, а PDF снимает).
 * Рисунки Phosphor — в `IconGlyphs` (собирает `php artisan icons:build`), свои — в `OWN`. Снаружи эти таблицы не зовут:
 * значок — только смыслом (`x-ui.icon`, `Icon`, в JS `lib/icon.js`).
 */
final class Icons
{
    /** Значки ссылкой на спрайт: веб-запрос в браузере (`ResolveSurface`); очереди, письма и PDF — нет. */
    public static bool $sprite = false;

    /**
     * Свои рисунки — то, что владелец выбирал поштучно до Phosphor, и чего в Phosphor нет. Поле, путь; `stroke` — обводкой
     * (true — 1,75, число — своя толщина; остальное залито), `rule` — правило заливки, `inline` — разметка целиком, только внутри страницы (маска в
     * спрайте по ссылке в Safari не рисуется).
     */
    public const OWN = [
        // «Написать» и «Изменить» — квадрат с карандашом вместо голого карандаша (18.12.2026, владелец: «от карандашика избавляемся»,
        // выбрал «В» из семи по макету `notes/mockups/compose-icon-2026-12-18.html`): Fluent UI System Icons `compose_24_regular`
        // (Microsoft, MIT) — тот же набор, что разделы таб-бара.
        'fluent-compose' => ['box' => '0 0 24 24', 'd' => 'M13.25 4a.75.75 0 0 1 0 1.5h-7c-.97 0-1.75.78-1.75 1.75v10.5c0 .97.78 1.75 1.75 1.75h10.5c.97 0 1.75-.78 1.75-1.75v-7a.75.75 0 0 1 1.5 0v7c0 1.8-1.46 3.25-3.25 3.25H6.25A3.25 3.25 0 0 1 3 17.75V7.25C3 5.45 4.46 4 6.25 4zm6.47-.78a.75.75 0 1 1 1.06 1.06L10.59 14.47 9 15l.53-1.6z'],
        // «Ещё» — три залитых кружка (12.11.2026, владелец: «точки слишком мелкие»): кружок ~1/6 значка, как ellipsis в iOS.
        'dots-big' => ['box' => '0 0 256 256', 'd' => 'M148,128a20,20,0,1,1-20-20A20,20,0,0,1,148,128ZM52,108a20,20,0,1,0,20,20A20,20,0,0,0,52,108Zm152,0a20,20,0,1,0,20,20A20,20,0,0,0,204,108Z'],
        // «Отправить» (05.12.2026, владелец: контурный самолётик — «просто отвратительный», выбрал «Web A как есть»):
        // Telegram Web A (Ajaxy/telegram-tt, send.svg, GPL-3.0), из поля 32 в 24.
        'tg-send' => ['box' => '0 0 24 24', 'd' => 'm 2.653 2.926 1.492 6.853 A 1.305 1.305 0 0 0 5.303 10.8 l 10.893 0.983 a 0.217 0.217 0 0 1 0 0.433 L 5.302 13.201 a 1.305 1.305 0 0 0 -1.157 1.022 l -1.492 6.852 a 0.87 0.87 0 0 0 1.222 0.971 l 19.535 -9.259 a 0.87 0.87 0 0 0 0 -1.571 L 3.875 1.957 a 0.87 0.87 0 0 0 -1.222 0.971z'],
        // «Ответить» и «Переслать» письма (17.11.2026, владелец: «как в Spark», «одна изогнутая, другая прямая»): Majesticons
        // `reply-line` (MIT) и Tabler `arrow-big-right` (MIT) обводкой.
        'spark-reply' => ['box' => '0 0 24 24', 'd' => 'M10.383 4.076A1 1 0 0 1 11 5v3.028c4.117.23 6.861 1.885 8.58 4.035C21.403 14.339 22 17.075 22 19a1 1 0 1 1-2 0c0-.502-.235-.942-.802-1.366c-.592-.443-1.477-.805-2.565-1.076c-1.804-.45-3.941-.594-5.633-.583V19a1 1 0 0 1-1.707.707l-7-7a1 1 0 0 1 0-1.414l7-7a1 1 0 0 1 1.09-.217zm8.843 11.267a8.762 8.762 0 0 0-1.207-2.03C16.574 11.505 14.122 10 10 10a1 1 0 0 1-1-1V7.414L4.414 12L9 16.586V15a1 1 0 0 1 .955-.999c1.888-.086 4.743.014 7.162.616a11.6 11.6 0 0 1 2.11.726z'],
        'spark-forward' => ['box' => '0 0 24 24', 'stroke' => true, 'd' => 'M4 9h8V5.414a1 1 0 0 1 1.707-.707l6.586 6.586a1 1 0 0 1 0 1.414l-6.586 6.586A1 1 0 0 1 12 18.586V15H4a1 1 0 0 1-1-1v-4a1 1 0 0 1 1-1'],
        // Лайк интереса (05.12.2026, владелец выбрал из шести: «remix больше понравился»): Remix Icon thumb-up-fill (Apache 2.0).
        'remix-like' => ['box' => '0 0 24 24', 'd' => 'M2 8.99997H5V21H2C1.44772 21 1 20.5523 1 20V9.99997C1 9.44769 1.44772 8.99997 2 8.99997ZM7.29289 7.70708L13.6934 1.30661C13.8693 1.13066 14.1479 1.11087 14.3469 1.26016L15.1995 1.8996C15.6842 2.26312 15.9026 2.88253 15.7531 3.46966L14.5998 7.99997H21C22.1046 7.99997 23 8.8954 23 9.99997V12.1043C23 12.3656 22.9488 12.6243 22.8494 12.8658L19.755 20.3807C19.6007 20.7554 19.2355 21 18.8303 21H8C7.44772 21 7 20.5523 7 20V8.41419C7 8.14897 7.10536 7.89462 7.29289 7.70708Z'],
        // Галочки своего сообщения тонкими линиями, как в Telegram (12.12.2026): одна — ушло, две внахлёст — прочитано, часики — ещё
        // не ушло. Поле 16×11 — в строку времени.
        'tick-sent' => ['box' => '0 0 16 11', 'stroke' => 1.5, 'd' => 'M3.5 5.8 6.4 8.6 12.5 1.8'],
        'tick-read' => ['box' => '0 0 16 11', 'stroke' => 1.5, 'd' => 'M1 5.8 3.9 8.6 10 1.8M7.4 8.1 7.9 8.6 14 1.8'],
        'tick-wait' => ['box' => '0 0 16 11', 'stroke' => 1.3, 'd' => 'M3.4 5.5a4.6 4.6 0 1 0 9.2 0a4.6 4.6 0 1 0-9.2 0M8 3v2.7l1.6 1'],
        // Прицеп — своего в Phosphor нет: короб, сцепка и колесо в той же сетке, что типы ТС (Phosphor fill).
        'trailer' => ['box' => '0 0 256 256', 'd' => 'M56 56h168a16 16 0 0 1 16 16v96a16 16 0 0 1-16 16H150a30 30 0 0 0-60 0H56a16 16 0 0 1-16-16V72a16 16 0 0 1 16-16ZM16 144h24v16H16a8 8 0 0 1 0-16ZM120 172a26 26 0 1 1 0 52a26 26 0 1 1 0-52Z'],
        // Разделы таб-бара (16.11.2026, владелец: «красивые иконки, заполненные, а не контурные»): Fluent UI System Icons
        // filled (Microsoft, MIT); кошелёк выбран из 43 вариантов. Поле подогнано по площади рисунка — размер оптически один.
        'tab-feed' => ['box' => '0 0 24 24', 'd' => 'M21 8.5v9.25c0 1.8-1.46 3.25-3.25 3.25H6.25A3.25 3.25 0 0 1 3 17.75V8.5h18ZM17.75 3C19.55 3 21 4.46 21 6.25V7H3v-.75C3 4.45 4.46 3 6.25 3h11.5Z'],
        'tab-mail' => ['box' => '0 0 24 24', 'd' => 'M22 8.6v8.15a3.25 3.25 0 0 1-3.07 3.24l-.18.01H5.25a3.25 3.25 0 0 1-3.24-3.07L2 16.75V8.61l9.65 5.05c.22.12.48.12.7 0L22 8.61ZM5.25 4h13.5a3.25 3.25 0 0 1 3.23 2.92L12 12.15 2.02 6.92a3.25 3.25 0 0 1 3.04-2.91L5.25 4h13.5-13.5Z'],
        // «Чаты» — два залитых пузыря рядом, как вкладка «Чаты» в Telegram (16.12.2026, владелец: «такая мне нравится гораздо больше»;
        // свой рисунок по силуэту их значка — сам значок из SF Symbols на сайт брать нельзя): передний слева с хвостиком вниз-влево,
        // задний справа и ниже с хвостиком вниз-вправо, между ними прорезь (маска). До того — два круга, как в WhatsApp.
        'tab-chats' => ['box' => '0 0 24 24', 'inline' => '<defs><mask id="tab-chats-cut"><rect x="-4" y="-4" width="32" height="32" fill="#fff"/><ellipse cx="9.1" cy="9.6" rx="10.5" ry="9.4" fill="#000"/><path d="M4.3 15.4 1.6 20.6 8.6 17.6" fill="#000" stroke="#000" stroke-width="2.6" stroke-linejoin="round"/></mask></defs><g fill="currentColor" stroke="currentColor" stroke-linejoin="round"><g mask="url(#tab-chats-cut)"><ellipse cx="15.2" cy="12.6" rx="8.6" ry="7.6" stroke="none"/><path d="M19.6 17.8 22.2 21.6 15.8 19.8Z" stroke-width="1.2"/></g><ellipse cx="9.1" cy="9.6" rx="9.1" ry="8" stroke="none"/><path d="M4.6 15.2 2.4 19.8 8.6 17.2Z" stroke-width="1.2"/></g>'],
        // Кабинет без фото — системный значок iOS «человек в круге» (person.crop.circle.fill): готовый person-circle из Ionicons (MIT,
        // рисован под iOS) — 16.12.2026, владелец: «свой рисовать не надо, найди хороший готовый, это системный значок iOS».
        'tab-profile' => ['box' => '0 0 512 512', 'd' => 'M256,48C141.31,48,48,141.31,48,256s93.31,208,208,208,208-93.31,208-208S370.69,48,256,48ZM205.78,164.82C218.45,151.39,236.28,144,256,144s37.39,7.44,50.11,20.94C319,178.62,325.27,197,323.79,216.76,320.83,256,290.43,288,256,288s-64.89-32-67.79-71.25C186.74,196.83,193,178.39,205.78,164.82ZM256,432a175.49,175.49,0,0,1-126-53.22,122.91,122.91,0,0,1,35.14-33.44C190.63,329,222.89,320,256,320s65.37,9,90.83,25.34A122.87,122.87,0,0,1,382,378.78,175.45,175.45,0,0,1,256,432Z'],
        'tab-wallet' => ['box' => '0.69 0.44 23.13 23.13', 'd' => 'M3 5v12.75C3 19.55 4.46 21 6.25 21h12c1.8 0 3.25-1.46 3.25-3.25v-8.5A3.25 3.25 0 0 0 19 6.09v-.84C19 4.01 18 3 16.75 3H5.25c-1.16 0-2.11.88-2.24 2zm2.25 1a.75.75 0 0 1 0-1.5h11.5c.41 0 .75.34.75.75V6zm11 7h2a.75.75 0 0 1 0 1.5h-2a.75.75 0 0 1 0-1.5'],
        // «Задачи» и «Уведомления» XCAR Tasks (13.12.2026): Fluent checkbox checked и alert, filled.
        'tab-tasks' => ['box' => '0 0 24 24', 'rule' => 'evenodd', 'd' => 'M18.25 3A2.75 2.75 0 0 1 21 5.75v12.5A2.75 2.75 0 0 1 18.25 21H5.75A2.75 2.75 0 0 1 3 18.25V5.75A2.75 2.75 0 0 1 5.75 3h12.5Zm-1.72 5.47a.75.75 0 0 0-1.06 0L10 13.94l-1.97-1.97a.75.75 0 1 0-1.06 1.06l2.5 2.5c.3.3.77.3 1.06 0l6-6a.75.75 0 0 0 0-1.06Z'],
        'tab-bell' => ['box' => '0 0 24 24', 'd' => 'M9.04 19.5h5.92a3 3 0 0 1-5.92 0ZM12 2.5a6.5 6.5 0 0 1 6.5 6.5v3.92l1.39 3.5a.75.75 0 0 1-.7 1.08H4.81a.75.75 0 0 1-.7-1.08l1.39-3.5V9A6.5 6.5 0 0 1 12 2.5Z'],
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

    /** Рисунок значка в нужном весе: id символа, поле, разметка внутри `<svg>`, только внутри страницы. */
    public static function shape(Icon $icon, string $weight): array
    {
        $glyph = $icon->glyph();
        if ($own = self::OWN[$glyph] ?? null) {
            $inner = $own['inline'] ?? '<path'.(isset($own['rule']) ? ' fill-rule="'.$own['rule'].'"' : '')
                .(! empty($own['stroke']) ? ' fill="none" stroke="currentColor" stroke-width="'.($own['stroke'] === true ? 1.75 : $own['stroke']).'" stroke-linecap="round" stroke-linejoin="round"' : '')
                .' d="'.$own['d'].'"/>';

            return ['i-'.$glyph, $own['box'], $inner, isset($own['inline'])];
        }
        $paths = IconGlyphs::ALL[$glyph] ?? [];
        $d = $paths[$weight] ?? $paths[$icon->weight()] ?? '';

        return ['i-'.$glyph.($weight === 'regular' ? '' : '-'.$weight), '0 0 256 256', $d === '' ? '' : '<path d="'.$d.'"/>', false];
    }

    /** Адрес спрайта с версией: поменяли значки — новый адрес. */
    public static function url(): string
    {
        static $url;

        return $url ??= '/icons.svg?v='.substr(md5(self::sprite()), 0, 8);
    }

    /**
     * Значок — `<svg>`: ссылкой на символ спрайта (краска — классом `.i`, `app.css`) или разметкой внутри с краской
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
            return '<svg viewBox="'.$box.'" class="'.trim('i '.$class).'"'.$tail.'><use href="'.self::url().'#'.$id.'"/></svg>';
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
                [$id, $box, $inner, $inline] = self::shape($icon, $weight);
                if (! $inline && $inner !== '') {
                    $symbols[$id] = '<symbol id="'.$id.'" viewBox="'.$box.'">'.$inner.'</symbol>';
                }
            }
        }

        return $svg = '<svg xmlns="http://www.w3.org/2000/svg">'.implode('', $symbols).'</svg>';
    }

    /** Значок картинкой `data:` для CSS (`icons:build` → `resources/css/icons.css`): чёрный — для `mask`, свой цвет — для фона. */
    public static function dataUri(Icon $icon, string $weight = '', string $color = 'black'): string
    {
        [, $box, $inner] = self::shape($icon, self::weight($icon, $weight));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="'.$box.'" fill="'.$color.'">'.str_replace('currentColor', $color, $inner).'</svg>';

        return 'url("data:image/svg+xml,'.rawurlencode($svg).'")';
    }
}

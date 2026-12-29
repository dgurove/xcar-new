<?php

/**
 * Сторож значков перед выкладкой (14.12.2026, владелец: «одна дверь, чтобы не было дубликатов в коде и при смене иконки в одном
 * месте она менялась везде»). Значок — только смыслом из `App\Support\Icon`; ловит:
 * - имя значка, которого нет в словаре: `x-ui.icon` / `x-ui.row-icon` `name`, `icon=` любого компонента, строки в `:name` / `:icon`,
 *   `icon: '…'`, `->icon('…')`, `'icon' => '…'`, тело `function icon()` в PHP, `icon('…')` в JS;
 * - свой `<svg>` в шаблонах и скриптах мимо двери (кроме того, что не значок: логотипы, картинки, схемы — `ALLOWED`; анимация
 *   или узор — пометкой «не значок» в той же или прошлой строке);
 * - `data:image/svg` в стилях мимо `resources/css/base/icons.css` (форма, а не значок, — с пометкой «не значок» в той же или прошлой строке);
 * - значок символом текста (20.12.2026, владелец: «прям ВСЕ, даже стрелочки»): `×`, `✓`, `‹`, `›`, `⌄`, `▾`, `↗`, `⋯` одни внутри тега
 *   или кнопки в шаблоне, строкой в JS, `content:` в стилях — только символ SF через дверь; `→` между числами и `×` умножения — текст;
 * - отставшие `IconGlyphs`, `icons.css`, `icon-map.js` (`php artisan icons:build --check`).
 * Выход 1 и список мест — если хоть что-то не так.
 *
 *   php scripts/icons-lint.php
 */

use App\Support\Icon;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$root = realpath(__DIR__.'/..');

/** Свой `<svg>` можно — это не значки интерфейса: знаки и логотипы, картинки, схемы, кольца. Путь от корня. */
const ALLOWED = [
    'resources/views/components/telegram/logo.blade.php',      // знак Telegram
    'resources/views/components/whatsapp/logo.blade.php',      // знак WhatsApp
    'resources/views/components/offer/migtorg-mark.blade.php', // знак Мигторга
    'resources/views/components/ui/pay-mark.blade.php',        // знаки СБП, SberPay, карт
    'resources/views/components/ui/spinner.blade.php',         // кольцо ожидания
    'resources/views/components/park/yard-plan.blade.php',     // схема парковки
    'resources/views/park/yards/plan-edit.blade.php',          // редактор схемы
    'resources/js/lib/updating.js',                            // кольцо обновления
    'resources/js/lib/icon.js',                                // сама дверь в JS
    'resources/js/lib/photo-fallback.js',                      // силуэт ТС вместо фото
];

$names = array_flip(array_map(fn (Icon $i) => $i->value, Icon::cases()));
$bad = [];
$rel = fn (string $f) => substr(realpath($f), strlen($root) + 1);
$line = fn (string $src, int $off) => substr_count($src, "\n", 0, $off) + 1;
$check = function (string $name, string $where) use ($names, &$bad) {
    if (! isset($names[$name])) {
        $bad[] = "{$where}: «{$name}» — нет в словаре App\\Support\\Icon";
    }
};
/** `<svg>`, что не значок (анимация, узор, схема): пометка «не значок» в той же или прошлой строке. */
$shape = function (string $src, int $off): bool {
    $start = strrpos(substr($src, 0, $off), "\n") ?: 0;
    $prev = strrpos(substr($src, 0, max(0, $start - 1)), "\n") ?: 0;
    $end = strpos($src, "\n", $off) ?: strlen($src);

    return str_contains(substr($src, $prev, $end - $prev), 'не значок');
};
/** Строки-значения в выражении: без ключей массивов и match (`'x' =>`), без сравнений (`=== 'x'`) и классов `text-…`. */
$values = function (string $expr): array {
    $expr = preg_replace("/\\[\\s*(['\"])[^'\"]*\\1\\s*\\]/", '', $expr);
    $expr = preg_replace("/(['\"])[^'\"]*\\1\s*(,\s*(['\"])[^'\"]*\\3\s*)*=>/", '=>', $expr);
    $expr = preg_replace("/(===?|!==?)\s*(['\"])[^'\"]*\\2|(['\"])[^'\"]*\\3\s*(===?|!==?)/", '', $expr);
    preg_match_all("/(['\"])([a-z][a-z0-9-]*)\\1/", $expr, $m);

    return array_filter($m[2], fn ($v) => ! str_starts_with($v, 'text-') && ! str_starts_with($v, 'bg-'));
};

$walk = function (string $dir, string $ext) use ($root) {
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if (str_ends_with($f->getFilename(), $ext)) {
            $out[] = $f->getPathname();
        }
    }
    sort($out);

    return $out;
};

/** Символ-значок текстом: один (с пробелами) между тегами, в строке JS или в `content:` стилей. */
const GLYPHS = '×|✓|✔|✕|✖|‹|›|⌄|▾|▴|↗|⋯|✦|✨|★|☆';
$glyphText = function (string $src, string $at, string $kind) use (&$bad, $line) {
    $src = preg_replace_callback('/\{\{--.*?--\}\}|\/\*.*?\*\//s', fn ($m) => str_repeat("\n", substr_count($m[0], "\n")), $src);
    $re = match ($kind) {
        'blade' => '/>\s*(?:'.GLYPHS.')\s*<|\s(?:'.GLYPHS.')<\/(?:button|a|span)>|>\s*\+\s*<\/button>/u',
        'js' => '/[\'"`>]\s*(?:'.GLYPHS.')\s*[\'"`<]/u',
        'css' => '/content:\s*[\'"][^\'"]*(?:'.GLYPHS.'|!|\+)[^\'"]*[\'"]|--mark-glyph/u',
    };
    if (preg_match_all($re, $src, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as [$hit, $off]) {
            $bad[] = $at.':'.$line($src, $off).': значок символом текста «'.trim(strip_tags($hit), " <>'\"`").'» — символ SF через дверь (x-ui.icon, icon(), var(--i-…))';
        }
    }
};

foreach ($walk('resources/views', '.blade.php') as $file) {
    $src = file_get_contents($file);
    $at = $rel($file);
    if (! str_starts_with($at, 'resources/views/emails/')) {
        $glyphText($src, $at, 'blade');
    }
    preg_match_all('/<x-[\w.:-]+\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', $src, $tags, PREG_OFFSET_CAPTURE);
    foreach ($tags[0] as [$tag, $off]) {
        $isIcon = (bool) preg_match('/^<x-ui\.(icon|row-icon)\b/', $tag);
        preg_match_all('/(?<=\s)(:?)(name|icon)="([^"]*)"/', $tag, $attrs, PREG_SET_ORDER);
        foreach ($attrs as [, $bind, $attr, $val]) {
            if ($attr === 'name' && ! $isIcon) {
                continue;
            }
            $where = $at.':'.$line($src, $off);
            if ($bind === '') {
                if (! str_contains($val, '{{')) {
                    $check($val, $where);
                }

                continue;
            }
            foreach ($values($val) as $v) {
                $check($v, $where);
            }
        }
    }
    // Значки, что шаблон собирает в @php: массивы и match с ключом icon, `$icon = …`.
    preg_match_all("/(\\\$icon\s*=(?!=)[^;]*;|'icon'\s*=>\s*'[^']*')/", $src, $sets, PREG_OFFSET_CAPTURE);
    foreach ($sets[0] as [$expr, $off]) {
        foreach ($values(preg_replace('/^\$icon\s*=/', '', str_replace("'icon' =>", '', $expr))) as $v) {
            $check($v, $at.':'.$line($src, $off));
        }
    }
    if (! in_array($at, ALLOWED, true) && preg_match_all('/<svg\b/', $src, $svg, PREG_OFFSET_CAPTURE)) {
        foreach ($svg[0] as [, $off]) {
            if (! $shape($src, $off)) {
                $bad[] = $at.':'.$line($src, $off).': свой <svg> — значок только через <x-ui.icon name="смысл">';
            }
        }
    }
}

foreach ($walk('app', '.php') as $file) {
    $at = $rel($file);
    if (str_starts_with($at, 'app/Support/Icon') || str_ends_with($at, 'IconsCommand.php')) {
        continue;
    }
    $src = file_get_contents($file);
    if ($at !== 'app/Support/Qr.php' && preg_match_all('/<svg\b/', $src, $svg, PREG_OFFSET_CAPTURE)) {
        foreach ($svg[0] as [, $off]) {
            if (! $shape($src, $off)) {
                $bad[] = $at.':'.$line($src, $off).': свой <svg> — значок только через Icons::svg / Icons::inline со смыслом';
            }
        }
    }
    preg_match_all("/(?:\bicon:\s*|->icon\(\s*|'icon'\s*=>\s*)'([^']*)'/", $src, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[1] as [$v, $off]) {
        $check($v, $at.':'.$line($src, $off));
    }
    preg_match_all('/function icon\([^)]*\)[^{]*\{(.*?)\n    \}/s', $src, $bodies, PREG_OFFSET_CAPTURE);
    foreach ($bodies[1] as [$body, $off]) {
        foreach (explode("\n", $body) as $i => $row) {
            $row = preg_replace('/^.*=>/', '', preg_replace('#//.*$#', '', $row));
            foreach ($values($row) as $v) {
                $check($v, $at.':'.($line($src, $off) + $i));
            }
        }
    }
}

foreach ($walk('resources/js', '.js') as $file) {
    $at = $rel($file);
    if ($at === 'resources/js/lib/icon-map.js') {
        continue;
    }
    $src = file_get_contents($file);
    $glyphText($src, $at, 'js');
    preg_match_all("/\bicon\(\s*'([^']+)'/", $src, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[1] as [$v, $off]) {
        $check(preg_replace('/--(fill|bold)$/', '', $v), $at.':'.$line($src, $off));
    }
    if (! in_array($at, ALLOWED, true) && preg_match_all('/<svg\b|createElementNS\([^)]*svg/', $src, $svg, PREG_OFFSET_CAPTURE)) {
        foreach ($svg[0] as [, $off]) {
            if ($shape($src, $off)) {
                continue;
            }
            $bad[] = $at.':'.$line($src, $off).": свой <svg> — значок только через icon('смысл') из lib/icon.js";
        }
    }
}

foreach (glob("$root/resources/css/*/*.css") as $file) {
    $at = $rel($file);
    if ($at === 'resources/css/base/icons.css') {
        continue;
    }
    $glyphText(file_get_contents($file), $at, 'css');
    $rows = file($file);
    foreach ($rows as $i => $row) {
        if (str_contains($row, 'data:image/svg') && ! str_contains($row, 'не значок') && ! str_contains($rows[$i - 1] ?? '', 'не значок')) {
            $bad[] = "{$at}:".($i + 1).': значок картинкой в стилях — var(--i-смысл) из icons.css';
        }
    }
}

if (Artisan::call('icons:build', ['--check' => true]) !== 0) {
    $bad[] = trim(Artisan::output());
}

if ($bad) {
    fwrite(STDERR, "Значки мимо двери App\\Support\\Icon:\n  ".implode("\n  ", array_unique($bad))."\n");
    exit(1);
}
echo "значки: всё через словарь, ".count($names)." смыслов\n";

<?php

/**
 * Сторож стилей перед выкладкой: сырые значения — только в блоках токенов (`@theme`, `:root`, `.dark`), остальное — дверями.
 * Ловит вне токенов:
 * - цвет числом (`#…`, `rgb()`), кроме масок (`mask`), `url()` и места с пометкой «как есть» в той же или прошлой строке;
 * - `font-size` в px (пиктограммы и план стоянки — с пометкой);
 * - капсулу `999px` / `9999px` (есть `--radius-pill` и `rounded-full`);
 * - ручную кривую `cubic-bezier(.2, .8, .2, 1)` (это `--ease-out`) и длительности до секунды числом (`.2s`, `150ms`);
 * - вес 500 (только таб-бар) и 700;
 * - `:hover` / `:active` с фоном у кнопки — наведение и нажатие только вуалью `press-veil` (строки, меню, календарь — списком ROWS);
 * - серый с синевой (синий канал выше красного и зелёного) — и в токенах, и в шаблонах, и в PHP: серые только ровные, R = G = B;
 * - класс, которого нет ни в шаблонах, ни в скриптах, ни в PHP (собранные по кусочкам — списком DYNAMIC).
 * Выход 1 и список мест.
 *
 *   php scripts/css-lint.php
 */

$root = realpath(__DIR__.'/..');
$files = glob($root.'/resources/css/*/*.css');
$files = array_filter($files, fn ($f) => basename($f) !== 'icons.css'); // собирается `icons:build`

/** Блоки токенов: здесь сырые значения и живут. */
const TOKEN_BLOCKS = ['@theme', ':root', '.dark', ':root, :host', ':root,:host', 'html.dark'];
/** Подсветка строк, меню и календаря — фоном строки, не вуалью кнопки. */
const ROWS = '/\b(row|rows|table|tr|menu-item|inbox-row|chat-row|search-link|search-all|search-hit|combobox-option|recipients-option|car-field-hint|bid-line-main|row-danger|activity-day|parsing-pick|deal-menu|date-cal|date-heading|calendar-month|segment|side-nav-item|list|partner-gallery-empty|passport-tile-img)\b/';
/** Классы, собранные по кусочкам: префиксы и имена библиотек. */
const DYNAMIC = ['row-icon-', 'state-', 'pill-', 'timeline-', 'file-icon-', 'surface-', 'avatar-hue-', 'cat-', 'col-', 'flash-',
    'trix-', 'pswp', 'turbo-', 'endOfContent', 'markedContent', 'sortable-', 'bid-row--', 'card--', 'arrive--', 'tone-', 'is-', 'has-',
    'plan-']; // `plan-` — x-park.yard-plan: 'plan-'.$mode
/** Картинки-сцены: свои оттенки и хореография — сырые цвета, кегли и длительности там нарочно (классы и наведение — проверяются). */
const SCENES = ['ice.css']; // окно заморозки: лёд, сосульки, капли
/** Холодный тон нарочно: лёд окна заморозки и страница под Telegram. */
const COLD = ['ice.css', 'telegram.css'];

$errors = [];
$classes = [];

foreach ($files as $file) {
    $src = file_get_contents($file);
    $lines = explode("\n", $src);
    $rel = substr($file, strlen($root) + 1);
    $seen = [];
    walk($src, 0, strlen($src), [], function (array $ctx, string $prelude, string $body, int $at) use (&$errors, &$classes, &$seen, $lines, $rel, $src) {
        $line = substr_count($src, "\n", 0, $at) + 1;
        $inTokens = (bool) array_intersect(array_map('trim', $ctx), TOKEN_BLOCKS) || in_array(trim($prelude), TOKEN_BLOCKS, true);
        $sel = trim(preg_replace('~/\*.*?\*/~s', '', $prelude));
        if ($sel !== '' && $sel[0] !== '@') {
            preg_match_all('/\.(-?[a-zA-Z_][\w-]*)/', $sel, $m);
            foreach ($m[1] as $c) {
                $classes[$c][] = "$rel:$line";
            }
        }
        // Один селектор — одно место в файле (в том же слое и условии): второе правило ниже молча перебивает первое.
        if ($sel !== '' && $sel[0] !== '@' && ! str_contains(implode(' ', $ctx), '@keyframes') && ! str_ends_with($rel, 'tokens.css')) {
            $key = preg_replace('/\s+/', ' ', implode(' > ', $ctx).' > '.$sel);
            isset($seen[$key]) ? $errors[] = "$rel:$line: «".mb_substr($sel, 0, 60)."» уже есть строкой {$seen[$key]} — одним правилом" : $seen[$key] = $line;
        }
        $scene = in_array(basename($rel), SCENES, true);
        if ($inTokens || str_starts_with($sel, '@keyframes') || str_starts_with($sel, '@property') || str_starts_with($sel, '@font-face')) {
            return;
        }
        $off = 0;
        foreach (preg_split('/;/', preg_replace_callback('~/\*.*?\*/~s', fn ($c) => str_repeat(' ', strlen($c[0])), $body)) as $decl) {
            $lead = strlen($decl) - strlen(ltrim($decl));
            $declLine = $line + substr_count($body, "\n", 0, min($off + $lead, strlen($body)));
            $off += strlen($decl) + 1;
            $decl = trim($decl);
            if ($decl === '' || ! str_contains($decl, ':')) {
                continue;
            }
            [$prop, $value] = array_map('trim', explode(':', $decl, 2));
            $raw = $scene || rawMarked($lines, $declLine);
            $where = "$rel:$declLine $sel";
            if (! $raw && ! str_starts_with($prop, '--') && ! preg_match('/mask|^content$/', $prop)
                && preg_match('/#[0-9a-fA-F]{3,8}\b|\brgba?\(\s*\d/', preg_replace('/url\([^)]*\)/', '', $value))) {
                $errors[] = "$where — цвет числом ($prop: $value): токен";
            }
            if (! $raw && $prop === 'font-size' && preg_match('/^\d+(\.\d+)?px$/', $value)) {
                $errors[] = "$where — font-size $value: ступень --text-*";
            }
            if (preg_match('/\b9{3,4}px\b/', $value)) {
                $errors[] = "$where — 999px: --radius-pill или rounded-full";
            }
            if (preg_match('/cubic-bezier\(\s*\.2\s*,\s*\.8\s*,\s*\.2\s*,\s*1\s*\)/', $value)) {
                $errors[] = "$where — ручная кривая: var(--ease-out)";
            }
            if (! $raw && preg_match('/^(transition|animation)/', $prop) && preg_match('/(?<![\d.])(0?\.[1-3]\d?s|1[0-9]{2}ms|2[0-9]{2}ms|3[0-5]0ms)\b/', $value)) {
                $errors[] = "$where — длительность числом ($value): --dur-fast | --dur | --dur-slow";
            }
            if ($prop === 'font-weight' && in_array($value, ['500', '700'], true) && ! preg_match('/\btab\b|tabbar/', $sel) && ! $raw) {
                $errors[] = "$where — вес $value: только 400 и 600";
            }
            if (in_array($prop, ['background', 'background-color'], true) && preg_match('/:(hover|active)\b/', $sel)
                && ! preg_match(ROWS, $sel) && ! rawMarked($lines, $declLine) && ! preg_match('/^(none|transparent|inherit)$/', $value)
                && ! in_array('@utility row-veil', array_map('trim', $ctx), true)) {
                $errors[] = "$where — фон при наведении или нажатии: вуаль press-veil";
            }
        }
    });
}

// Мёртвые классы.
$corpus = '';
foreach (['resources/views', 'resources/js', 'app', 'config', 'routes'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (preg_match('/\.(php|js|mjs|html)$/', $f->getFilename())) {
            $corpus .= file_get_contents($f->getPathname())."\n";
        }
    }
}
foreach ($classes as $c => $where) {
    if (preg_match('/^\d/', $c)) {
        continue;
    }
    foreach (DYNAMIC as $p) {
        if (str_starts_with($c, $p)) {
            continue 2;
        }
    }
    // Вариант `блок--вид` чаще собирают из куска (`'case--'.$kind`, `pass-state--{{ … }}`).
    if (str_contains($c, '--') && str_contains($corpus, substr($c, 0, strpos($c, '--') + 2))) {
        continue;
    }
    if (! preg_match('/(?<![\w-])'.preg_quote($c, '/').'(?![\w-])/', $corpus)) {
        $errors[] = $where[0]." — класс .$c нигде не используется: убрать";
    }
}

foreach (coldGreys($root) as $e) {
    $errors[] = $e;
}

if ($errors) {
    echo implode("\n", array_unique($errors))."\n";
    echo count(array_unique($errors))." мест — сырое значение, синева в сером или мёртвый класс; токен или дверь (пометка «как есть» — для исключений)\n";
    exit(1);
}
echo "стили: сырые значения только в токенах, серые ровные\n";

/** Серые с синевой: каналы почти равны (разброс до 14), но синий выше обоих. Системные серые Apple такие все (#8e8e93, 120 120 128). */
function coldGreys(string $root): array
{
    $found = [];
    foreach (['resources/css', 'resources/views', 'resources/js', 'app'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
            if (! in_array($f->getExtension(), ['css', 'php', 'js'], true) || in_array($f->getBasename(), [...COLD, 'icons.css'], true)) {
                continue;
            }
            $lines = explode("\n", file_get_contents($f->getPathname()));
            foreach ($lines as $i => $text) {
                preg_match_all('/#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})(?:[0-9a-f]{2})?\b|rgba?\(\s*(\d{1,3})[ ,]+(\d{1,3})[ ,]+(\d{1,3})/i', $text, $m, PREG_SET_ORDER);
                foreach ($m as $c) {
                    [$r, $g, $b] = $c[1] !== '' ? array_map('hexdec', array_slice($c, 1, 3)) : array_map('intval', array_slice($c, 4, 3));
                    if ($b > $r && $b > $g && $b - min($r, $g) <= 14 && ! rawMarked($lines, $i + 1)) {
                        $found[] = substr($f->getPathname(), strlen($root) + 1).':'.($i + 1)." — серый с синевой {$c[0]}: ровный, R = G = B";
                    }
                }
            }
        }
    }

    return $found;
}

/** «как есть» в той же или прошлой строке — нарочное исключение. */
function rawMarked(array $lines, int $line): bool
{
    return str_contains($lines[$line - 1] ?? '', 'как есть') || str_contains($lines[$line - 2] ?? '', 'как есть');
}

/** Обход блоков CSS: на каждое правило — колбэк с цепочкой предков, шапкой и телом (без вложенных блоков). */
function walk(string $s, int $from, int $to, array $ctx, callable $each): void
{
    $i = $from;
    $boundary = $from;
    while ($i < $to) {
        if (substr($s, $i, 2) === '/*') {
            $e = strpos($s, '*/', $i + 2);
            $i = $e === false ? $to : $e + 2;
            continue;
        }
        $ch = $s[$i];
        if ($ch === '"' || $ch === "'") {
            $j = $i + 1;
            while ($j < $to && $s[$j] !== $ch) {
                $j += $s[$j] === '\\' ? 2 : 1;
            }
            $i = $j + 1;
            continue;
        }
        if ($ch === ';' || $ch === '}') {
            $boundary = $i + 1;
            $i++;
            continue;
        }
        if ($ch === '{') {
            $prelude = substr($s, $boundary, $i - $boundary);
            $end = blockEnd($s, $i);
            $inner = substr($s, $i + 1, $end - $i - 1);
            // Тело без вложенных блоков — свои объявления правила.
            $own = ownBody($inner);
            $sel = trim(preg_replace('~/\*.*?\*/~s', '', $prelude));
            $each($ctx, $prelude, $own, $i + 1);
            walk($s, $i + 1, $end, array_merge($ctx, [$sel]), $each);
            $i = $end + 1;
            $boundary = $i;
            continue;
        }
        $i++;
    }
}

/** Тело правила без вложенных блоков (вложенные — точкой с запятой). */
function ownBody(string $inner): string
{
    $out = '';
    $d = 0;
    $n = strlen($inner);
    for ($k = 0; $k < $n; $k++) {
        if (substr($inner, $k, 2) === '/*') {
            $e = strpos($inner, '*/', $k + 2);
            $e = $e === false ? $n : $e + 2;
            if ($d === 0) {
                $out .= substr($inner, $k, $e - $k);
            }
            $k = $e - 1;
            continue;
        }
        $c = $inner[$k];
        if ($c === '{') {
            $d++;
            if ($d === 1) {
                // шапка вложенного блока не объявление: срезать до прошлой границы
                $cut = max(strrpos($out, ';') === false ? -1 : strrpos($out, ';'), strrpos($out, '}') === false ? -1 : strrpos($out, '}'));
                $out = substr($out, 0, $cut + 1);
            }
            continue;
        }
        if ($c === '}') {
            $d--;
            if ($d === 0) {
                $out .= ';';
            }
            continue;
        }
        if ($d === 0) {
            $out .= $c;
        } elseif ($c === "\n") {
            $out .= "\n"; // строки вложенного блока — для номера строки объявлений после него
        }
    }

    return $out;
}

function blockEnd(string $s, int $open): int
{
    $d = 0;
    $n = strlen($s);
    for ($k = $open; $k < $n; $k++) {
        if (substr($s, $k, 2) === '/*') {
            $k = strpos($s, '*/', $k + 2) + 1;
            continue;
        }
        if ($s[$k] === '{') {
            $d++;
        } elseif ($s[$k] === '}') {
            $d--;
            if ($d === 0) {
                return $k;
            }
        }
    }

    return $n;
}

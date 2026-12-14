<?php

namespace App\Support\Console;

use App\Support\Icon;
use App\Support\Icons;
use Illuminate\Console\Command;

/**
 * Собирает значки из словаря смыслов (`Icon`, 14.12.2026): пути Phosphor — в `app/Support/IconGlyphs.php`, значки для CSS —
 * в `resources/css/icons.css` (только те `var(--i-…)`, что есть в стилях), словарь для JS — в `resources/js/lib/icon-map.js`, силуэты
 * типов ТС для заглушки кадра — в `resources/js/lib/blank-shapes.js`. Руками эти файлы не правят. `--check` ничего не пишет, а отвечает ошибкой, если файлы отстали от словаря (зовёт
 * `scripts/icons-lint.php`).
 */
final class IconsCommand extends Command
{
    protected $signature = 'icons:build {--check : только сверить, ничего не писать} {--shape=* : напечатать рисунки смыслов JSON-ом (поле и путь, залитый, если есть) — для scripts/icons.mjs}';

    protected $description = 'Собрать значки из словаря смыслов Icon';

    private const PHOSPHOR = 'node_modules/@phosphor-icons/core/assets';

    private const GLYPHS = 'app/Support/IconGlyphs.php';

    private const CSS = 'resources/css/icons.css';

    private const JS = 'resources/js/lib/icon-map.js';

    private const BLANKS = 'resources/js/lib/blank-shapes.js';

    public function handle(): int
    {
        if ($this->option('shape')) {
            return $this->shapes($this->option('shape'));
        }
        $glyphs = $this->glyphs();
        if ($glyphs === null) {
            return self::FAILURE;
        }
        $files = [self::GLYPHS => $this->glyphsPhp($glyphs)];
        // CSS и JS читают пути из таблицы, поэтому — после неё: свежая таблица подставляется в класс до сборки.
        if (! class_exists(\App\Support\IconGlyphs::class, false)) {
            eval('?>'.$files[self::GLYPHS]);
        }
        $files[self::CSS] = $this->css();
        $files[self::JS] = $this->js();
        $files[self::BLANKS] = $this->blanks();

        $stale = [];
        foreach ($files as $path => $text) {
            $full = base_path($path);
            if ((is_file($full) ? file_get_contents($full) : null) === $text) {
                continue;
            }
            $stale[] = $path;
            if (! $this->option('check')) {
                file_put_contents($full, $text);
            }
        }
        if ($this->option('check')) {
            foreach ($stale as $path) {
                $this->error("{$path} отстал от словаря: php artisan icons:build");
            }

            return $stale ? self::FAILURE : self::SUCCESS;
        }
        $this->info($stale ? 'Обновлено: '.implode(', ', $stale) : 'Всё свежее');

        return self::SUCCESS;
    }

    /** Пути Phosphor всех рисунков словаря в нужных весах: рисунок => [вес => путь]. */
    private function glyphs(): ?array
    {
        $want = [];
        foreach (Icon::cases() as $icon) {
            if (isset(Icons::OWN[$icon->glyph()])) {
                continue;
            }
            foreach ($icon->weights() as $weight) {
                $want[$icon->glyph()][$weight] = true;
            }
        }
        ksort($want);
        $out = [];
        foreach ($want as $glyph => $weights) {
            foreach (['regular', 'fill', 'bold'] as $weight) {
                if (! isset($weights[$weight])) {
                    continue;
                }
                $file = base_path(self::PHOSPHOR."/{$weight}/{$glyph}".($weight === 'regular' ? '' : "-{$weight}").'.svg');
                if (! is_file($file)) {
                    $this->error("Нет рисунка Phosphor «{$glyph}» ({$weight}): {$file}");

                    return null;
                }
                preg_match_all('/<path d="([^"]+)"/', file_get_contents($file), $m);
                $out[$glyph][$weight] = implode('', $m[1]);
            }
        }

        return $out;
    }

    private function glyphsPhp(array $glyphs): string
    {
        $rows = '';
        foreach ($glyphs as $glyph => $weights) {
            $rows .= "        '{$glyph}' => [";
            $rows .= implode(', ', array_map(fn ($w, $d) => "'{$w}' => '{$d}'", array_keys($weights), $weights));
            $rows .= "],\n";
        }

        return "<?php\n\nnamespace App\\Support;\n\n/**\n * Пути Phosphor (MIT, `@phosphor-icons/core`) для словаря `Icon`, поле 256. Собирает `php artisan icons:build` — руками не править.\n */\nfinal class IconGlyphs\n{\n    public const ALL = [\n{$rows}    ];\n}\n";
    }

    /** `--i-<смысл>[--fill|--bold][--<цвет>]` — каждая такая переменная, что встречается в стилях. */
    private function css(): string
    {
        $used = [];
        foreach (glob(resource_path('css/*.css')) as $file) {
            if (basename($file) === 'icons.css') {
                continue;
            }
            preg_match_all('/var\(\s*(--i-[a-z0-9-]+)/', file_get_contents($file), $m);
            foreach ($m[1] as $name) {
                $used[$name] = true;
            }
        }
        ksort($used);
        $lines = '';
        foreach (array_keys($used) as $name) {
            $parts = explode('--', substr($name, 4));
            $icon = Icon::tryFrom(array_shift($parts));
            if ($icon === null) {
                $this->warn("{$name}: нет такого смысла в Icon");

                continue;
            }
            $weight = in_array($parts[0] ?? '', ['regular', 'fill', 'bold'], true) ? array_shift($parts) : '';
            $color = isset($parts[0]) && preg_match('/^[0-9a-f]{3}([0-9a-f]{3})?$/', $parts[0]) ? '#'.$parts[0] : 'black';
            $uri = str_replace(rawurlencode('fill="black"'), rawurlencode('fill="'.$color.'"'), Icons::dataUri($icon, $weight));
            $lines .= "  {$name}: {$uri};\n";
        }

        return "/* Значки для CSS из словаря `App\\Support\\Icon`: собирает `php artisan icons:build` по `var(--i-…)` в стилях, руками не править.\n   `--i-смысл` — чёрный, для `mask`; `--i-смысл--bold`, `--i-смысл--fill` — вес; последним `--9a9a9a` — свой цвет (для `background-image`). */\n:root {\n{$lines}}\n";
    }

    /** Силуэты типов ТС и картинки путями — заглушка вместо кадра в `<img>` (`lib/photo-fallback.js`): там ссылкой на спрайт нельзя. */
    private function blanks(): string
    {
        $rows = '';
        foreach (Icon::cases() as $icon) {
            if (str_starts_with($icon->value, 'cat-') || $icon === Icon::Photo) {
                [, $box, $inner] = Icons::shape($icon, Icons::weight($icon, 'fill'));
                preg_match('/ d="([^"]+)"/', $inner, $d);
                $rows .= "    '{$icon->value}': ['{$box}', '{$d[1]}'],\n";
            }
        }

        return "// Силуэты типов ТС для заглушки вместо кадра (`lib/photo-fallback.js`) из `App\\Support\\Icon`: собирает `php artisan icons:build`,\n// руками не править. Смысл => [поле, путь].\nexport default {\n{$rows}};\n";
    }

    /** Рисунки смыслов JSON-ом: смысл => {box, inner} (залитый вес, если он есть у смысла). */
    private function shapes(array $names): int
    {
        $out = [];
        foreach ($names as $name) {
            $icon = Icon::tryFrom($name);
            if ($icon === null) {
                $this->error("Нет смысла «{$name}»");

                return self::FAILURE;
            }
            [, $box, $inner] = Icons::shape($icon, Icons::weight($icon, 'fill'));
            $out[$name] = ['box' => $box, 'inner' => $inner];
        }
        $this->line(json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /** Смысл (и смысл--вес) => [id символа спрайта, поле]; только то, что есть в спрайте. */
    private function js(): string
    {
        $map = [];
        foreach (Icon::cases() as $icon) {
            foreach ($icon->weights() as $weight) {
                [$id, $box, , $inline] = Icons::shape($icon, $weight);
                if (! $inline) {
                    $map[$icon->value.($weight === $icon->weight() ? '' : '--'.$weight)] = [$id, $box];
                }
            }
        }

        $rows = implode('', array_map(fn ($k, $v) => "    '{$k}': ['{$v[0]}', '{$v[1]}'],\n", array_keys($map), $map));

        return "// Словарь значков для JS из `App\\Support\\Icon`: собирает `php artisan icons:build`, руками не править. Рисует `lib/icon.js`.\nexport const ICONS = {\n{$rows}};\n";
    }
}

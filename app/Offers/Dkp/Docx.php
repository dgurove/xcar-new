<?php

namespace App\Offers\Dkp;

use RuntimeException;
use ZipArchive;

/**
 * Договор в Word — сборщик (18.12.2026, владелец: «нормально сделать генерацию договоров в docx, чтобы подставлять данные, скачивали
 * docx и могли редактировать спокойно»; «"____" сделано намеренно, данные вписаны в эти "____", удалять их не надо»; «по центру линии»).
 * Вёрстка — та, что владелец принял у бланка прямой сделки 11.12.2026 (прежний сборщик на Node, `scripts/dkp-blank`): A4, поля
 * 20/10/20/20 мм, Times New Roman 12, абзац 1,25 см, номер страницы внизу посередине. Поле — как в Word делают формы: линия —
 * подчёркнутая табуляция до своей позиции (при наборе сжимается, а не расползается); значение встаёт подчёркнутым текстом по центру
 * линии (`field`), линия остаётся с обеих сторон и кончается там же — стёрли текст, линия цела. Короткий пропуск внутри фразы —
 * подчёркнутые неразрывные пробелы (`gap`), значение — посередине пропуска (`inline`). Ширина текста — по метрикам Liberation Serif
 * (метрически = Times New Roman, `metrics.json`), чтобы знать, сколько линии осталось.
 *
 * Пакет — оболочка `resources/docs/dkp/shell.docx` (стили, настройки, колонтитулы с номером страницы, тема), заменяется только
 * `word/document.xml`. Тексты договоров — `Offers\Dkp\{OwnerText,PrimeText,RosText}`, данные — `Offers\DkpDocument`.
 */
final class Docx
{
    public const MM = 56.7; // twips в миллиметре

    public const WIDTH = 180; // ширина текста, мм: 210 минус поля 20 и 10

    /** Место подсказки под полем (строка 8 pt «точно») и шаг строк полей: подсказка встаёт в тот же зазор, шаг одинаковый. */
    public const HINT = 220;

    private const FONT = 'Times New Roman';

    /** @var list<list<string>> абзацы и таблицы по разделам (договор, акт) */
    private array $parts = [[]];

    private bool $afterHint = false;

    /** После таблицы — воздух до следующего абзаца (5 pt), как в бланке. */
    private bool $afterTable = false;

    private static ?array $metrics = null;

    /**
     * Данные сделки жёлтым (18.12.2026, владелец: «то, что вставлено, выделять, чтобы сразу глазами определить и поправить»; «только в
     * Word», «только данные сделки»): включает `Contract::build(marks: true)` на время сборки Word; PDF и отпечаток — без.
     */
    public static bool $marks = false;

    /**
     * Линия под вписанным (22.12.2026, выбор при скачивании — `x-deal.dkp-options`). Выключена — значение идёт обычным текстом строки, а
     * линия остаётся только там, где данных нет: подпись, дату, пробег вписывают ручкой.
     */
    public static bool $lines = true;

    public static function tw(float $mm): int
    {
        return (int) min(round($mm * self::MM), round(self::WIDTH * self::MM));
    }

    /** Ширина строки в мм, Times 12 (`metrics.json`, как `textMm` прежнего сборщика). */
    public static function textMm(string $t, bool $bold = false, float $pt = 12): float
    {
        $m = (self::$metrics ??= json_decode((string) file_get_contents(resource_path('docs/dkp/metrics.json')), true))[$bold ? 'bold' : 'regular'];
        $w = 0.0;
        foreach (mb_str_split($t) as $c) {
            $w += $m[$c] ?? 0.5;
        }

        return $w * $pt * 0.3528;
    }

    /** Ширина неразрывного пробела Times 12, мм. */
    public static function nbsp(): float
    {
        return self::textMm("\u{00a0}");
    }

    /** Неразрывные пробелы: «п. 1.1», «№ 5», «20__ г.», «10 дней». */
    public static function nb(string $t): string
    {
        $t = preg_replace('/(^|[\s(])(п\.|ст\.|№) /u', "$1$2\u{00a0}", $t);

        return preg_replace('/ (г\.|шт\.|мин\.|дней)/u', "\u{00a0}$1", $t);
    }

    // ——— Куски строки ———

    /** @param array{b?: bool, u?: bool, sz?: int, hl?: bool} $o */
    public static function run(string $t, array $o = []): string
    {
        if ($t === '') {
            return '';
        }

        // Управляющие знаки (вставка из PDF, распознавание) в XML запрещены: с ними Word считает файл повреждённым.
        $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', ' ', $t);

        return '<w:r>'.self::rpr($o).'<w:t xml:space="preserve">'.htmlspecialchars($t, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</w:t></w:r>';
    }

    /** Знак табуляции; подчёркнутый — это и есть линия поля. */
    public static function tab(bool $underline = false): string
    {
        return '<w:r>'.self::rpr(['u' => $underline]).'<w:tab/></w:r>';
    }

    /** Короткий пропуск: подчёркнутые неразрывные пробелы. */
    public static function gap(int $n): string
    {
        return $n > 0 ? self::run(str_repeat("\u{00a0}", $n), ['u' => true]) : '';
    }

    /** Разрыв строки внутри абзаца. */
    public static function br(): string
    {
        return '<w:r>'.self::rpr().'<w:br/></w:r>';
    }

    private static function rpr(array $o = []): string
    {
        $f = self::FONT;

        return '<w:rPr><w:rFonts w:ascii="'.$f.'" w:cs="'.$f.'" w:eastAsia="'.$f.'" w:hAnsi="'.$f.'"/>'
            .(! empty($o['b']) ? '<w:b/><w:bCs/>' : '')
            // Порядок свойств — по схеме Word (размер раньше подчёркивания), иначе Word считает файл повреждённым.
            .(isset($o['sz']) ? '<w:sz w:val="'.$o['sz'].'"/><w:szCs w:val="'.$o['sz'].'"/>' : '')
            .(! empty($o['hl']) ? '<w:highlight w:val="yellow"/>' : '')
            .(! empty($o['u']) ? '<w:u w:val="single" w:color="000000"/>' : '')
            .'<w:lang w:val="ru-RU"/></w:rPr>';
    }

    /** Кусок данных сделки обычным текстом (реквизиты покупателя, собственник): в Word жёлтым (`$marks`). */
    public static function value(?string $t): string
    {
        return self::run(self::nb((string) $t), ['hl' => self::$marks]);
    }

    /** «**жирный**» и «[[6]]» (пропуск в 6 знаков) внутри строки. */
    public static function runs(string $s, array $o = []): string
    {
        $out = '';
        foreach (preg_split('/(\*\*[^*]+\*\*|\[\[\d+\]\])/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
            $out .= match (true) {
                str_starts_with($p, '**') => self::run(self::nb(substr($p, 2, -2)), [...$o, 'b' => true]),
                str_starts_with($p, '[[') => self::gap((int) substr($p, 2, -2)),
                default => self::run(self::nb($p), $o),
            };
        }

        return $out;
    }

    /**
     * Значение внутри фразы (номер договора, цена, № договора комиссии): посередине подчёркнутого пропуска не короче `min` мм,
     * пусто — сам пропуск, как в бланке.
     */
    public static function inline(?string $value, float $min): string
    {
        $value = trim((string) $value);
        $n = max(3, (int) round($min / self::nbsp()));
        if ($value === '') {
            return self::gap($n);
        }
        if (! self::$lines) {
            return self::run($value, ['hl' => self::$marks]);
        }
        $side = max(1, (int) floor(($n * self::nbsp() - self::textMm($value)) / 2 / self::nbsp()));

        return self::gap($side).self::run($value, ['u' => true, 'hl' => self::$marks]).self::gap($side);
    }

    /**
     * Значение в линии поля шириной `$w` мм, что кончается табуляцией: по центру — подчёркнутые пробелы слева, текст, подчёркнутая
     * табуляция до позиции справа. Пусто — как в бланке: пробелы на половину линии (начать писать с середины) и табуляция.
     * Значение шире линии — мельче, до 8 pt; и так не влезло — без пробелов, текст переносится, табуляции нет (иначе она ушла бы к
     * следующей позиции).
     */
    public static function field(?string $value, float $w): string
    {
        $value = trim((string) $value);
        $nb = self::nbsp();
        if ($value === '') {
            return self::gap(max(1, (int) floor($w / 2 / $nb))).self::tab(true);
        }
        if (! self::$lines) {
            return self::run($value, ['hl' => self::$marks]);
        }
        // Не влезает в линию — мельче, но не меньше 8 pt (шагом 0,5 pt): «выдан» паспорта и адрес почти у половины шире линии
        // (18.12.2026), а без табуляции хвост строки — «код подразделения» и его поле — съезжал.
        $room = $w - 2 * $nb;
        $pt = 12.0;
        $t = self::textMm($value);
        if ($t > $room) {
            $pt = max(8.0, floor(24 * $room / $t) / 2);
            $t = self::textMm($value, false, $pt);
        }
        $o = ['u' => true, 'hl' => self::$marks] + ($pt < 12 ? ['sz' => (int) round($pt * 2)] : []);
        if ($t > $room) {
            return self::run($value, $o);
        }

        return self::gap(max(1, (int) floor(($w - $t) / 2 / $nb))).self::run($value, $o).self::tab(true);
    }

    /** Поле рисуется линией: пустое — всегда, вписанное — пока линии включены. Без линии нет и табуляции до её конца. */
    private static function lined(?string $value): bool
    {
        return self::$lines || trim((string) $value) === '';
    }

    // ——— Абзацы ———

    /**
     * @param  array{align?: string, indent?: bool, before?: int, after?: int, keep?: bool, lines?: bool, tabs?: list<array{0: string, 1: float}>, line?: int, exact?: bool}  $o
     */
    public function para(string $runs, array $o = []): void
    {
        $before = $o['before'] ?? 0;
        if ($this->afterHint) {
            $before = max(0, $before - self::HINT);
            $this->afterHint = false;
        }
        if ($this->afterTable) {
            $before = max($before, 100);
            $this->afterTable = false;
        }
        $this->parts[array_key_last($this->parts)][] = '<w:p>'.self::ppr($o + ['before' => $before]).$runs.'</w:p>';
    }

    private static function ppr(array $o, string $extra = ''): string
    {
        $tabs = '';
        foreach ($o['tabs'] ?? [] as [$type, $mm]) {
            $tabs .= '<w:tab w:val="'.$type.'" w:pos="'.self::tw($mm).'"/>';
        }
        $spacing = '<w:spacing w:after="'.($o['after'] ?? 0).'" w:before="'.($o['before'] ?? 0).'"'
            .(isset($o['line']) ? ' w:line="'.$o['line'].'" w:lineRule="'.(! empty($o['exact']) ? 'exact' : 'auto').'"' : '').'/>';

        return '<w:pPr>'.(! empty($o['keep']) ? '<w:keepNext/>' : '').(($o['lines'] ?? true) ? '<w:keepLines/>' : '')
            .($tabs !== '' ? '<w:tabs>'.$tabs.'</w:tabs>' : '').$spacing
            .'<w:ind w:firstLine="'.(! empty($o['indent']) ? 709 : 0).'"/>'
            .'<w:jc w:val="'.($o['align'] ?? 'both').'"/>'.$extra.'</w:pPr>';
    }

    /** Абзац текста: по ширине, отступ 1,25 см. */
    public function p(string $runs, array $o = []): void
    {
        $this->para($runs, $o + ['indent' => true]);
    }

    /** Заголовок раздела: полужирный по центру. */
    public function sec(string $t): void
    {
        $this->para(self::run($t, ['b' => true]), ['align' => 'center', 'before' => 200, 'after' => 100, 'keep' => true]);
    }

    /**
     * Строка полей. Части: строка — подпись («**Продавец**» жирно, «[[6]]» — пропуск), `['to' => мм, 'v' => значение]` — линия до
     * позиции со значением по центру, `['col' => мм]` — пустая табуляция до позиции (строки блока начинаются вровень).
     *
     * @param  list<string|array{to?: float, v?: ?string, col?: float}>  $parts
     */
    public function fields(array $parts, array $o = []): void
    {
        $x = ! empty($o['indent']) ? 12.5 : 0.0;
        $runs = '';
        $tabs = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $runs .= self::runs($part);
                $gaps = preg_match_all('/\[\[(\d+)\]\]/', $part, $m) ? array_sum(array_map('intval', $m[1])) : 0;
                $x += self::textMm(preg_replace('/\*\*|\[\[\d+\]\]/', '', $part), str_contains($part, '**')) + $gaps * self::nbsp();
            } elseif (isset($part['col'])) {
                $runs .= self::tab();
                $tabs[] = ['left', $part['col']];
                $x = $part['col'];
            } elseif (! self::lined($part['v'] ?? null)) {
                // Без своей позиции табуляции: на ней кончилась бы следующая пустая линия.
                $runs .= self::field($part['v'], 0);
                $x += self::textMm(trim($part['v']));
            } else {
                $runs .= self::field($part['v'] ?? null, $part['to'] - $x);
                $tabs[] = [$part['to'] >= self::WIDTH ? 'right' : 'left', $part['to']];
                $x = $part['to'];
            }
        }
        $this->para($runs, ['tabs' => $tabs, 'align' => 'left', 'indent' => ! empty($o['indent']), 'before' => $o['before'] ?? self::HINT,
            'keep' => $o['keep'] ?? true]);
    }

    /**
     * Подсказки под линиями: 8 pt, интервал «точно», каждая — табуляцией по центру своей линии (`at` — середина в мм). `v` — что в поле:
     * вписано без линии — подсказка не нужна.
     */
    public function hints(array $hints, bool $keep = true): void
    {
        $hints = array_values(array_filter($hints, fn ($h) => self::lined($h['v'] ?? null)));
        if ($hints === []) {
            return;
        }
        $runs = '';
        foreach ($hints as $h) {
            $runs .= self::tab().self::run($h['t'], ['sz' => 16]);
        }
        $this->para($runs, ['tabs' => array_map(fn ($h) => ['center', $h['at']], $hints), 'align' => 'left', 'before' => 0,
            'after' => self::HINT - 160, 'line' => 160, 'exact' => true, 'keep' => $keep, 'lines' => false]);
        $this->afterHint = true;
    }

    /** «Приложение № 1 к договору…» — справа вверху, строками. */
    public function right(array $lines): void
    {
        foreach ($lines as $i => $t) {
            $this->para(self::runs($t), ['align' => 'right', 'after' => $i === count($lines) - 1 ? 240 : 0]);
        }
    }

    /** Заголовок документа: две полужирные строки по центру. */
    public function title(string $title, string $sub): void
    {
        $this->para(self::runs($title, ['b' => true]), ['align' => 'center', 'keep' => true]);
        $this->para(self::run($sub, ['b' => true]), ['align' => 'center', 'keep' => true]);
    }

    /** «г. ______» слева (линия до 60 мм, город — по центру), справа у поля — дата готовыми кусками (`runs`). */
    public function head(?string $city, string $dateRuns): void
    {
        $this->para(self::run('г. ').self::field($city, 60 - self::textMm('г. ')).self::tab().$dateRuns,
            ['tabs' => [...(self::lined($city) ? [['left', 60]] : []), ['right', self::WIDTH]], 'align' => 'left', 'before' => 240]);
    }

    // ——— Таблицы ———

    /** Таблица ТС рамкой: подпись | значение (пусто — клетка для ручки). @param list<array{0: string, 1: ?string}> $rows */
    public function car(array $rows, float $left = 78): void
    {
        $cols = [self::tw($left), self::tw(self::WIDTH) - self::tw($left)];
        $b = '<w:top w:val="single" w:color="000000" w:sz="4"/><w:left w:val="single" w:color="000000" w:sz="4"/>'
            .'<w:bottom w:val="single" w:color="000000" w:sz="4"/><w:right w:val="single" w:color="000000" w:sz="4"/>'
            .'<w:insideH w:val="single" w:color="000000" w:sz="4"/><w:insideV w:val="single" w:color="000000" w:sz="4"/>';
        $cell = fn (string $runs, int $w) => '<w:tc><w:tcPr><w:tcW w:type="dxa" w:w="'.$w.'"/><w:tcMar><w:top w:type="dxa" w:w="30"/>'
            .'<w:left w:type="dxa" w:w="80"/><w:bottom w:type="dxa" w:w="30"/><w:right w:type="dxa" w:w="80"/></w:tcMar><w:vAlign w:val="center"/>'
            .'</w:tcPr><w:p>'.self::ppr(['align' => 'left']).$runs.'</w:p></w:tc>';
        $xml = '<w:tbl><w:tblPr><w:tblW w:type="dxa" w:w="'.array_sum($cols).'"/><w:tblBorders>'.$b.'</w:tblBorders><w:tblLayout w:type="fixed"/></w:tblPr>'
            .'<w:tblGrid><w:gridCol w:w="'.$cols[0].'"/><w:gridCol w:w="'.$cols[1].'"/></w:tblGrid>';
        foreach ($rows as [$label, $value]) {
            $xml .= '<w:tr><w:trPr><w:cantSplit/><w:trHeight w:val="425" w:hRule="atLeast"/></w:trPr>'
                .$cell(self::run($label), $cols[0]).$cell(self::run(trim((string) $value), ['hl' => self::$marks]), $cols[1]).'</w:tr>';
        }
        $this->parts[array_key_last($this->parts)][] = $xml.'</w:tbl>';
        $this->afterHint = false;
        $this->afterTable = true;
    }

    /**
     * Две колонки без рамок (реквизиты и подписи сторон): в каждой — абзацы готовыми кусками строк. Строки не делятся между
     * страницами и держатся со следующей: заголовок «Продавец | Покупатель» не остаётся внизу листа без подписей.
     *
     * @param  list<array{0: list<string>, 1: list<string>}>  $rows
     */
    public function columns(array $rows): void
    {
        $w = (int) round(self::tw(self::WIDTH) / 2);
        $cell = fn (array $lines) => '<w:tc><w:tcPr><w:tcW w:type="dxa" w:w="'.$w.'"/><w:tcMar><w:left w:type="dxa" w:w="0"/><w:right w:type="dxa" w:w="113"/></w:tcMar></w:tcPr>'
            .($lines === [] ? '<w:p>'.self::ppr(['align' => 'left', 'keep' => true]).'</w:p>'
                : implode('', array_map(fn ($l) => '<w:p>'.self::ppr(['align' => 'left', 'keep' => true]).$l.'</w:p>', $lines))).'</w:tc>';
        $xml = '<w:tbl><w:tblPr><w:tblW w:type="dxa" w:w="'.($w * 2).'"/><w:tblLayout w:type="fixed"/><w:tblCellMar><w:left w:type="dxa" w:w="0"/><w:right w:type="dxa" w:w="0"/></w:tblCellMar></w:tblPr>'
            .'<w:tblGrid><w:gridCol w:w="'.$w.'"/><w:gridCol w:w="'.$w.'"/></w:tblGrid>';
        foreach ($rows as [$l, $r]) {
            $xml .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>'.$cell($l).$cell($r).'</w:tr>';
        }
        $this->parts[array_key_last($this->parts)][] = $xml.'</w:tbl>';
        $this->afterHint = false;
    }

    /** Новый раздел (акт): с новой страницы, номера страниц с 1. */
    public function section(): void
    {
        $this->parts[] = [];
        $this->afterHint = false;
    }

    // ——— Пакет ———

    public function xml(): string
    {
        $sect = fn (string $rid) => '<w:sectPr><w:footerReference w:type="default" r:id="'.$rid.'"/><w:pgSz w:w="11906" w:h="16838" w:orient="portrait"/>'
            .'<w:pgMar w:top="1134" w:right="567" w:bottom="1134" w:left="1134" w:header="567" w:footer="567" w:gutter="0"/>'
            .'<w:pgNumType w:start="1"/><w:docGrid w:linePitch="360"/></w:sectPr>';
        $body = '';
        $last = count($this->parts) - 1;
        foreach ($this->parts as $i => $items) {
            $body .= implode('', $items);
            if ($i < $last) {
                // Раздел кончается абзацем со своими свойствами страницы (колонтитул — свой у каждого раздела).
                $body .= '<w:p><w:pPr><w:spacing w:after="0" w:before="0" w:line="20" w:lineRule="exact"/>'.$sect('rId6').'</w:pPr></w:p>';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            .'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.$sect($last > 0 ? 'rId7' : 'rId6').'</w:body></w:document>';
    }

    /**
     * Разметка для PDF. LibreOffice на конце строки прячет неразрывные пробелы вместе с подчёркиванием: в абзаце по ширине пустая линия
     * «от ____ г.» пропадала. Там она — знаками «_» той же длины (знак вдвое шире пробела); Word и отпечаток договора прежние.
     */
    public function pdfXml(): string
    {
        $run = '<w:r>(?:(?!</w:r>).)*</w:r>';

        return preg_replace_callback('~<w:p>(?:(?!</w:p>).)*<w:jc w:val="both"/>(?:(?!</w:p>).)*</w:p>~su', function ($p) use ($run) {
            $parts = preg_split('~('.$run.')~su', $p[0], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            $lined = fn ($i) => str_contains($parts[$i] ?? '', '<w:u ');
            $out = '';
            foreach ($parts as $i => $part) {
                // Рядом подчёркнутое значение или табуляция — это поля вокруг значения, не пустая линия.
                $out .= $lined($i) && ! $lined($i - 1) && ! $lined($i + 1)
                    ? preg_replace_callback('~<w:u [^>]*/>(.*<w:t [^>]*>)(\x{00a0}{3,})(?=</w:t>)~su', fn ($m) => $m[1].str_repeat('_', (int) round(mb_strlen($m[2]) / 2)), $part)
                    : $part;
            }

            return $out;
        }, $this->xml());
    }

    /** Файл .docx: оболочка с нашим `document.xml` и названием документа. `$pdf` — для сборки PDF (`pdfXml`). */
    public function bytes(string $title, bool $pdf = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dkp');
        copy(resource_path('docs/dkp/shell.docx'), $path);
        try {
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                throw new RuntimeException('Оболочка договора не открылась');
            }
            $zip->addFromString('word/document.xml', $pdf ? $this->pdfXml() : $this->xml());
            if (($core = $zip->getFromName('docProps/core.xml')) !== false) {
                $zip->addFromString('docProps/core.xml', preg_replace('~<dc:title>.*?</dc:title>~s', '<dc:title>'.htmlspecialchars($title, ENT_XML1).'</dc:title>', $core));
            }
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }
}

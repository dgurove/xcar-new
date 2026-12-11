<?php

namespace App\Billing\Acts;

use App\Support\TempFile;
use App\Support\XlsxNumber;
use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use RuntimeException;
use ZipArchive;

/**
 * Прежний файл страховой, заполненный нашими данными (`resources/templates/acts`). Метки — `{имя}` в тексте ячейки или
 * абзаца; строка таблицы, где стоят метки строк, — образец: размножается на каждую строку данных со своим видом
 * (стиль, объединения, высота). Ячейка «#=…» — формула: `{r}` — её строка, `{first}` / `{last}` — первая и последняя
 * строки данных. Ячейка целиком из одной метки получает значение своим типом: число — числом, дата — датой Excel.
 * В Word строка-образец — `<w:tr>` с метками строк, формул нет.
 */
final class Template
{
    /**
     * @param  array<string, scalar|DateTimeInterface|null>  $vars
     * @param  list<array<string, scalar|DateTimeInterface|null>>  $rows
     * @param  list<string>  $rowKeys  метки строк — по ним находится строка-образец
     */
    public static function fill(string $template, array $vars, array $rows, array $rowKeys): string
    {
        $path = resource_path('templates/acts/'.$template);
        $out = TempFile::path('act-', pathinfo($template, PATHINFO_EXTENSION));
        match (pathinfo($template, PATHINFO_EXTENSION)) {
            'xlsx' => self::xlsx($path, $out, $vars, $rows, $rowKeys),
            'docx' => self::docx($path, $out, $vars, $rows, $rowKeys),
        };

        return $out;
    }

    private static function xlsx(string $path, string $out, array $vars, array $rows, array $rowKeys): void
    {
        $book = IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        $isRowCell = fn ($v) => is_string($v) && (bool) array_filter([...$rowKeys, '#', 'r'], fn ($k) => str_contains($v, '{'.$k.'}'));
        $sample = null;
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if ($isRowCell($cell->getValue())) {
                    $sample = $row->getRowIndex();
                    break 2;
                }
            }
        }
        if (! $sample) {
            throw new RuntimeException('В шаблоне '.basename($path).' нет строки-образца');
        }
        $cells = [];
        foreach ($sheet->getRowIterator($sample, $sample)->current()->getCellIterator() as $cell) {
            if ($cell->getValue() !== null && $cell->getValue() !== '') {
                $cells[$cell->getColumn()] = (string) $cell->getValue();
            }
        }
        $merges = array_values(array_filter($sheet->getMergeCells(), fn ($m) => preg_match('/^([A-Z]+)'.$sample.':([A-Z]+)'.$sample.'$/', $m)));
        $n = max(1, count($rows));
        if ($n > 1) {
            $sheet->insertNewRowBefore($sample + 1, $n - 1);
        }
        $first = $sample;
        $last = $sample + $n - 1;
        $hi = Coordinate::columnIndexFromString($sheet->getHighestColumn());
        foreach (range(0, $n - 1) as $i) {
            $r = $sample + $i;
            $data = ($rows[$i] ?? []) + ['#' => $rows ? $i + 1 : null, 'r' => $r];
            if ($i > 0) {
                // Вид строки — как у образца: стиль по ячейкам, объединения, высота.
                for ($c = 1; $c <= $hi; $c++) {
                    $col = Coordinate::stringFromColumnIndex($c);
                    $sheet->duplicateStyle($sheet->getStyle($col.$sample), $col.$r);
                }
                foreach ($merges as $m) {
                    $sheet->mergeCells(str_replace((string) $sample, (string) $r, $m));
                }
            }
            // Текст — посередине по вертикали (09.11.2026, владелец: «выравнивание по вертикали, а не по низу»); высота — по
            // содержанию (`fitRows` ниже).
            $sheet->getStyle('A'.$r.':'.Coordinate::stringFromColumnIndex($hi).$r)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            // Высота образца из шаблона (у СОГАЗа 55,5) — не наша: строка без переноса иначе вышла бы втрое выше соседних.
            $sheet->getRowDimension($r)->setRowHeight(-1);
            foreach ($cells as $col => $text) {
                $kind = self::put($sheet, $col.$r, $text, $data + ['first' => $first, 'last' => $last]);
                // По горизонтали — по смыслу значения (11.12.2026, владелец: «даты и суммы справа, тексты и номера убытка слева»;
                // в прежних файлах стояло вперемешку, а «по центру» — бред): номер строки — по центру.
                // Строки — чёрным: в приложении РГС номер убытка был красным, как пометка в черновике.
                $sheet->getStyle($col.$r)->getFont()->getColor()->setRGB('000000');
                $align = $sheet->getStyle($col.$r)->getAlignment();
                $align->setHorizontal(match ($kind) {
                    'index' => Alignment::HORIZONTAL_CENTER,
                    'number' => Alignment::HORIZONTAL_RIGHT,
                    default => Alignment::HORIZONTAL_LEFT,
                });
                // Текст переносится, а не режется соседней ячейкой («Land Rover Range Rover Evoque … VIN …»); номера и коды
                // (убыток, VIN, полис, госномер, любое значение одним словом) — никогда: «SGZA000 / 2619991 / DN№00000» — «кринж»,
                // столбцу добавляется ширина (`widen`). Отступов от рамки нет ни у текста, ни у чисел (11.12.2026, владелец: «бесят, смысла не имеют»). Число и дата
                // не переносятся (в шаблоне эвакуации у даты стоял перенос, и вместо даты выходило «###»).
                $align->setIndent(0);
                if ($kind === 'number') {
                    $align->setWrapText(false);
                    $format = $sheet->getStyle($col.$r)->getNumberFormat();
                    // Число — по-русски, «4 500,00» (`XlsxNumber`). Без формата — с копейками, если они есть, иначе целым: дни
                    // приходят и дробью (30.0 у РГС), а суммы во всех шаблонах стоят в своём денежном формате.
                    if ($format->getFormatCode() === NumberFormat::FORMAT_GENERAL) {
                        $v = $sheet->getCell($col.$r)->getValue();
                        $format->setFormatCode(is_float($v) && fmod($v, 1.0) != 0.0 ? XlsxNumber::MONEY : XlsxNumber::INT);
                    } else {
                        $format->setFormatCode(XlsxNumber::ru($format->getFormatCode()));
                    }
                }
                if ($kind === 'text') {
                    $key = preg_match('/^\{([^}]+)\}$/', trim($text), $m) ? $m[1] : null;
                    $value = (string) $sheet->getCell($col.$r)->getValue();
                    $code = in_array($key, ['ref', 'vin', 'policy', 'plate'], true) || ! preg_match('/\s/u', trim($value));
                    $align->setWrapText(! $code);
                }
            }
        }
        $all = $vars + ['first' => $first, 'last' => $last];
        foreach ($sheet->getRowIterator() as $row) {
            if ($row->getRowIndex() >= $first && $row->getRowIndex() <= $last) {
                continue;
            }
            foreach ($row->getCellIterator() as $cell) {
                $v = $cell->getValue();
                if (is_string($v) && (str_contains($v, '{') || str_starts_with($v, '#='))) {
                    // Итог формулой — число, справа, как суммы строк, в своей рамке со всех сторон (у эвакуации СОГАЗа она
                    // была открыта сверху).
                    if (self::put($sheet, $cell->getCoordinate(), $v, $all) === 'number' && str_starts_with($v, '#=')) {
                        $sheet->getStyle($cell->getCoordinate())->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                        $format = $sheet->getStyle($cell->getCoordinate())->getNumberFormat();
                        $format->setFormatCode($format->getFormatCode() === NumberFormat::FORMAT_GENERAL ? XlsxNumber::MONEY : XlsxNumber::ru($format->getFormatCode()));
                        if (str_contains($v, 'SUM(')) {
                            $range = $cell->getMergeRange() ?: $cell->getCoordinate();
                            $sheet->getStyle($range)->getBorders()->getOutline()->setBorderStyle(Border::BORDER_MEDIUM);
                        }
                    }
                }
            }
        }
        // Правый край документа — край таблицы (последний столбец строки-образца): объединения шире (подпись «G:T») за ним
        // не печатаются, и текст переносится по краю листа, а не по ширине объединения.
        $edge = max(array_map(fn ($col) => Coordinate::columnIndexFromString($col), [...array_keys($cells), ...array_map(fn ($m) => explode(':', preg_replace('/\d+/', '', $m))[1], $merges)]));
        // Шрифт один — Arial (11.12.2026, владелец): в прежних файлах страховых часть ячеек была Calibri и с засечками.
        // Шрифт книги не трогаем: по нему Excel считает ширину столбцов, и приложение РГС уезжало за край листа. Calibri и
        // прочие — в Arial на десятую мельче: Arial шире, и VIN в прежнем столбце переносился.
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $font = $sheet->getStyle($cell->getCoordinate())->getFont();
                if ($font->getName() !== 'Arial') {
                    $font->setName('Arial')->setSize(round((float) ($font->getSize() ?: 11) * 0.9 * 2) / 2);
                }
            }
        }
        self::widen($sheet, $first, $last);
        self::fitRows($sheet, $first, $last, $edge);
        self::frame($sheet, $sample, $last, $merges, array_keys($cells), $edge);
        // Фильтр в шапке таблицы прежнего файла акту не нужен — стрелки в каждой клетке шапки.
        $sheet->setAutoFilter('');
        IOFactory::createWriter($book, 'Xlsx')->save($out);
    }

    /**
     * Высота строк с переносом — по тексту (11.12.2026, владелец: «огромный отступ после Исполнитель, Заказчик, Основание»;
     * номер убытка «1822-82 MT 7946GL/AOND№0000001» в таблице читался как «1822-82 MT»). Высота «авто» в файле не помогает:
     * Excel и Numbers при открытии не подбирают её ни у объединённых ячеек, ни у переносимых строк данных — строка оставалась
     * в одну линию, а у реквизитов — прежней высоты образца с дырой. Считаем сами: строк текста по ширине ячейки (с
     * объединёнными столбцами) и кеглю, высота — строки × межстрочный плюс поля. Ячейки, объединённые на несколько строк
     * (шапка таблицы, заключительный абзац), и строки без переноса не трогаются.
     */
    private static function fitRows($sheet, int $first, int $last, int $edge): void
    {
        $spans = [];
        $tall = [];
        foreach ($sheet->getMergeCells() as $range) {
            [[$c1, $r1], [$c2, $r2]] = array_map(fn ($x) => Coordinate::coordinateFromString($x), explode(':', $range));
            if ($r1 !== $r2) {
                for ($r = (int) $r1; $r <= (int) $r2; $r++) {
                    $tall[$r] = true;
                }

                continue;
            }
            $from = Coordinate::columnIndexFromString($c1);
            $spans[$c1.$r1] = range($from, max($from, min($edge, Coordinate::columnIndexFromString($c2))));
        }
        $metric = self::metric($sheet);
        $default = (float) ($sheet->getParent()->getDefaultStyle()->getFont()->getSize() ?: 11);
        $width = $metric['pt'];
        foreach ($sheet->getRowIterator() as $row) {
            $r = $row->getRowIndex();
            if (isset($tall[$r])) {
                continue;
            }
            $need = 0.0;
            foreach ($row->getCellIterator() as $cell) {
                $text = $cell->getValue();
                $style = $sheet->getStyle($cell->getCoordinate());
                if (! is_string($text) || $text === '' || str_starts_with($text, '=') || ! $style->getAlignment()->getWrapText()) {
                    continue;
                }
                $cols = $spans[$cell->getCoordinate()] ?? [Coordinate::columnIndexFromString($cell->getColumn())];
                // Скрытый столбец (у РГС — «Дата ДКП») не печатается и высоту не задаёт.
                if (array_sum(array_map($width, $cols)) <= 0) {
                    continue;
                }
                $box = array_sum(array_map($width, $cols)) - 4 - $style->getAlignment()->getIndent() * 9;
                $font = $style->getFont();
                $size = (float) ($font->getSize() ?: $default);
                $lines = 0;
                foreach (explode("\n", $text) as $part) {
                    $lines += self::lines($part, $size, (bool) $font->getBold(), max(10, $box));
                }
                $need = max($need, $lines * $size * 1.25 + 4);
            }
            if ($need > 0) {
                $sheet->getRowDimension($r)->setRowHeight(round($need, 2));
                // Вне таблицы подпись строки («Исполнитель:») — вровень с первой строкой текста, а не у низа.
                if ($r < $first || $r > $last) {
                    $sheet->getStyle('A'.$r.':'.$sheet->getHighestColumn().$r)->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
                }
            }
        }
    }

    /**
     * Ячейка строки данных без переноса (числа, даты, номера убытка, VIN) не умещается — столбцу добавляется ширина: последнему
     * столбцу объединения, ровно на нехватку. Лист печатается «по ширине страницы», таблица чуть ужмётся целиком, но номер
     * останется одной строкой, а сумма — не «###».
     */
    private static function widen($sheet, int $first, int $last): void
    {
        $spans = self::spans($sheet);
        $metric = self::metric($sheet);
        for ($r = $first; $r <= $last; $r++) {
            foreach ($sheet->getRowIterator($r, $r)->current()->getCellIterator() as $cell) {
                $style = $sheet->getStyle($cell->getCoordinate());
                if ($cell->getValue() === null || $cell->getValue() === '' || $style->getAlignment()->getWrapText()
                    || ! $sheet->getColumnDimension($cell->getColumn())->getVisible()) {
                    continue;
                }
                // Формула с ошибкой (пустая цена, деление на ноль) — не повод не собрать акт: такая ячейка ширину не задаёт.
                try {
                    $text = (string) $cell->getFormattedValue();
                } catch (\Throwable) {
                    continue;
                }
                $font = $style->getFont();
                $need = self::textWidth($text, (float) ($font->getSize() ?: 8), (bool) $font->getBold()) * 1.06
                    + 6 + $style->getAlignment()->getIndent() * 14;
                $cols = $spans[$cell->getCoordinate()] ?? [Coordinate::columnIndexFromString($cell->getColumn())];
                $have = array_sum(array_map($metric['pt'], $cols));
                $visible = array_values(array_filter($cols, fn ($c) => $sheet->getColumnDimensionByColumn($c)->getVisible()));
                if ($need > $have && $visible) {
                    $dim = $sheet->getColumnDimensionByColumn(end($visible));
                    $w = $dim->getWidth() > 0 ? $dim->getWidth() : $metric['fallback'];
                    $dim->setWidth(round($w + ($need - $have) / 0.75 / $metric['digit'] + 0.5, 2));
                }
            }
        }
    }

    /** Объединения в одну строку: левая ячейка → номера столбцов. */
    private static function spans($sheet): array
    {
        $spans = [];
        foreach ($sheet->getMergeCells() as $range) {
            [[$c1, $r1], [$c2, $r2]] = array_map(fn ($x) => Coordinate::coordinateFromString($x), explode(':', $range));
            if ($r1 === $r2) {
                $spans[$c1.$r1] = range(Coordinate::columnIndexFromString($c1), Coordinate::columnIndexFromString($c2));
            }
        }

        return $spans;
    }

    /**
     * Ширина столбца в пунктах. Ширина Excel — в знаках «0» шрифта книги (Arial 8 — 6 px, Calibri 11 — 7 px) плюс 5 px полей;
     * в пунктах — ×0,75.
     *
     * @return array{pt: callable(int): float, digit: float, fallback: float}
     */
    private static function metric($sheet): array
    {
        $bookFont = $sheet->getParent()->getDefaultStyle()->getFont();
        $default = (float) ($bookFont->getSize() ?: 11);
        $digit = max(5, $bookFont->getName() === 'Calibri' ? round($default * 0.64) : ceil($default * 0.7));
        // Столбец без своей ширины PhpSpreadsheet записывает шириной 9,10; скрытый — ноль (у эвакуации СОГАЗа под «Началом» два
        // скрытых, и дата выходила «###»).
        $fallback = 9.10;

        return ['digit' => $digit, 'fallback' => $fallback, 'pt' => function (int $col) use ($sheet, $digit, $fallback) {
            $dim = $sheet->getColumnDimensionByColumn($col);
            if (! $dim->getVisible()) {
                return 0.0;
            }
            $w = $dim->getWidth();

            return (($w > 0 ? $w : $fallback) * $digit + 5) * 0.75;
        }];
    }

    /**
     * Рамка таблицы одним правилом (11.12.2026, владелец: «где-то тонкие, где-то толстые, где-то их вообще нет»): в прежних
     * файлах страховых линии были как попало, у строки-образца — только сверху. Шапка и строки данных — тонкая сетка,
     * контур — толстый; итог под таблицей — своей толстой рамкой из шаблона.
     *
     * @param  list<string>  $merges  объединения строки-образца
     * @param  list<string>  $cols  столбцы с метками строки-образца
     */
    private static function frame($sheet, int $sample, int $last, array $merges, array $cols, int $edge): void
    {
        $left = min(array_map(fn ($col) => Coordinate::columnIndexFromString($col), [...$cols, ...array_map(fn ($m) => explode(':', preg_replace('/\d+/', '', $m))[0], $merges)]));
        // Шапка — строка над образцом и все, что объединены с ней по вертикали («№» на две строки).
        $top = $sample - 1;
        foreach ($sheet->getMergeCells() as $range) {
            [[, $r1], [, $r2]] = array_map(fn ($x) => Coordinate::coordinateFromString($x), explode(':', $range));
            if ((int) $r2 === $sample - 1) {
                $top = min($top, (int) $r1);
            }
        }
        $box = Coordinate::stringFromColumnIndex($left).$top.':'.Coordinate::stringFromColumnIndex($edge).$last;
        // Шапка — посередине по вертикали (в прежних файлах — у верха, у низа, как попало).
        $sheet->getStyle(Coordinate::stringFromColumnIndex($left).$top.':'.Coordinate::stringFromColumnIndex($edge).($sample - 1))
            ->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $borders = $sheet->getStyle($box)->getBorders();
        $borders->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $borders->getOutline()->setBorderStyle(Border::BORDER_MEDIUM);
    }

    /** Строк при переносе по словам: слово шире ячейки рвётся по ширине («SGZA0002619991D№0000001» в узком столбце). */
    private static function lines(string $text, float $size, bool $bold, float $box): int
    {
        // Запас на расхождение метрик (LibreOffice, Numbers): слово, которое рвётся посредине, — с запасом побольше; лишняя
        // строка воздуха лучше обрезанного номера, но лишняя у слова, что влезает, делает строки разной высоты.
        $fits = $box * 0.97;
        $breaks = $box * 0.85;
        $lines = 1;
        $used = 0.0;
        $space = self::textWidth(' ', $size, $bold);
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $w = self::textWidth($word, $size, $bold);
            if ($used > 0 && $used + $space + $w <= $fits) {
                $used += $space + $w;

                continue;
            }
            if ($used > 0) {
                $lines++;
            }
            $lines += $w > $fits ? (int) max(0, ceil($w / $breaks) - 1) : 0;
            $used = $w > $fits ? fmod($w, $breaks) : $w;
        }

        return $lines;
    }

    /** Ширина текста в пунктах для Arial: заглавные и цифры шире строчных, пробел узкий; жирный — на десятую шире. */
    private static function textWidth(string $text, float $size, bool $bold): float
    {
        $em = 0.0;
        foreach (mb_str_split($text) as $ch) {
            $em += match (true) {
                $ch === ' ' => 0.28,
                in_array($ch, ['.', ',', ':', ';', 'i', 'l', 'I', '|', '!', "'", 'j', 'f', 't', 'r', '(', ')', '/', '-'], true) => 0.33,
                $ch === '№' || $ch === 'Ш' || $ch === 'Щ' || $ch === 'Ж' || $ch === 'M' || $ch === 'W' || $ch === 'Ю' || $ch === 'м' || $ch === 'ш' || $ch === 'щ' || $ch === 'ж' || $ch === 'ю' || $ch === 'w' || $ch === 'm' => 0.85,
                mb_strtoupper($ch) === $ch && mb_strtolower($ch) !== $ch => 0.68,
                ctype_digit($ch) => 0.56,
                default => 0.54,
            };
        }

        return $em * $size * ($bold ? 1.1 : 1.0);
    }

    /** Значение ячейки; вид значения — для выравнивания строки данных: `index` — номер строки, `number` — число, дата, формула. */
    private static function put($sheet, string $coord, string $text, array $data): string
    {
        $cell = $sheet->getCell($coord);
        if (str_starts_with($text, '#=')) {
            $cell->setValue('='.self::subst(substr($text, 2), $data, false));

            return 'number';
        }
        if (preg_match('/^\{([^}]+)\}$/', trim($text), $m) && array_key_exists($m[1], $data)) {
            $v = $data[$m[1]];
            if ($m[1] === '#') {
                $cell->setValueExplicit($v, $v === null ? DataType::TYPE_NULL : DataType::TYPE_NUMERIC);

                return 'index';
            }
            if ($v instanceof DateTimeInterface) {
                $cell->setValue(ExcelDate::PHPToExcel($v));
                // Дата — всегда «28.03.2026»: формат прежних файлов «m/d/yyyy» Excel на маке показывал «3/28/26».
                $sheet->getStyle($coord)->getNumberFormat()->setFormatCode('dd.mm.yyyy');

                return 'number';
            }
            if (is_int($v) || is_float($v)) {
                $cell->setValueExplicit($v, DataType::TYPE_NUMERIC);

                return 'number';
            }
        }
        $value = self::subst($text, $data, false);
        $cell->setValueExplicit($value === '' ? null : $value, $value === '' ? DataType::TYPE_NULL : DataType::TYPE_STRING);

        return 'text';
    }

    private static function subst(string $text, array $data, bool $xml): string
    {
        return preg_replace_callback('/\{([^}{]+)\}/', function ($m) use ($data, $xml) {
            if (! array_key_exists($m[1], $data)) {
                return $m[0];
            }
            $v = $data[$m[1]];
            $s = $v instanceof DateTimeInterface ? $v->format('d.m.Y') : (string) $v;

            return $xml ? str_replace("\n", '</w:t><w:br/><w:t xml:space="preserve">', htmlspecialchars($s, ENT_XML1)) : $s;
        }, $text);
    }

    private static function docx(string $path, string $out, array $vars, array $rows, array $rowKeys): void
    {
        copy($path, $out);
        $zip = new ZipArchive;
        $zip->open($out);
        $xml = $zip->getFromName('word/document.xml');
        $xml = preg_replace_callback('/<w:tr[ >](?:(?!<w:tr[ >]).)*?<\/w:tr>/s', function ($m) use ($rows, $rowKeys) {
            $tr = $m[0];
            if (! array_filter([...$rowKeys, '#'], fn ($k) => str_contains($tr, '{'.$k.'}'))) {
                return $tr;
            }

            return implode('', array_map(fn ($i) => self::subst($tr, $rows[$i] + ['#' => $i + 1], true), array_keys($rows)));
        }, $xml);
        $xml = self::subst($xml, $vars, true);
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();
    }
}

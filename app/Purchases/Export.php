<?php

namespace App\Purchases;

use App\Support\Pdf;
use App\Support\XlsxNumber;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Единственная выгрузка закупки. Excel — тот самый файл Carcade с диска
 * (`source_file`): только лист с машинами, колонки как есть (их «Свод» и
 * прочие листы выбрасываются — владельцу не нужны), в «Предложение клиента» —
 * наша цена (`price_final`); по галке «Цены менеджеров» справа «Максимальная»,
 * «Минимальная» и колонка на менеджера. PDF — та же таблица компактно.
 * Остальные галки: строки с предложениями, строки без. Упрощённая (`short`)
 * — отдельный файл: только ДЛ и наша цена.
 */
final class Export
{
    public const PARTS = ['priced' => 'С предложениями', 'unpriced' => 'Без предложений', 'managers' => 'Цены менеджеров'];

    private const CAR = ['ДЛ', 'Марка', 'Модель', 'Год', 'Тип', 'Город', 'Размещение', 'Наша цена'];

    private const FILL = 'F0F7D8';

    /** @param list<string> $parts */
    public function xlsx(Purchase $purchase, array $parts, string $path): string
    {
        $file = $purchase->source_file ? Storage::disk('private')->path($purchase->source_file) : null;
        if (! $file || ! is_file($file)) {
            throw new RuntimeException('Файла поставщика нет, его нужно загрузить в шторке');
        }
        $s = new OffersSummary($purchase);
        $cars = $s->cars->keyBy(fn (Car $c) => mb_strtolower(trim($c->dl)));
        // Декабрьский файл Carcade отформатирован до строки 1703 и колонки DV: целиком каждое удаление строки сдвигало
        // 200 тыс. ячеек (0,2–7 с на строку). Поэтому шапка — сначала по первым десяти строкам, потом только колонки таблицы.
        $reader = IOFactory::createReaderForFile($file);
        $reader->setReadFilter(new ReadCells(rows: 10));
        $head = $reader->load($file);
        [$headSheet, $headerRow, $dlCol, $lastCol] = $this->carsSheet($head);
        $title = $headSheet->getTitle();
        $head->disconnectWorksheets();
        $reader->setReadFilter(new ReadCells(columns: $lastCol));
        $book = $reader->load($file);
        $sheet = $book->getSheetByNameOrThrow($title);
        // Остальные листы файла (сводная «Свод», срезы, пустые) — вон: сводная после удаления строк всё равно битая.
        foreach (array_reverse($book->getAllSheets(), true) as $i => $other) {
            if ($other !== $sheet) {
                $book->removeSheetByIndex($i);
            }
        }
        foreach ($book->getDefinedNames() as $name) {
            if ($name->getWorksheet() !== $sheet || ! str_contains($name->getValue(), '!') || ! str_starts_with(ltrim($name->getValue(), "'"), $sheet->getTitle())) {
                $book->removeDefinedName($name->getName(), $name->getWorksheet());
            }
        }

        // Умная таблица после удаления строк не сходится с диапазоном — Excel просит «восстановить». Вместо неё автофильтр.
        foreach ($sheet->getTableCollection() as $table) {
            $sheet->removeTableByName($table->getName());
        }
        $keepPriced = in_array('priced', $parts, true);
        $keepUnpriced = in_array('unpriced', $parts, true);
        $moved = $purchase->cars()->whereHas('offer')->get()->pluck('dl')->map(fn ($d) => mb_strtolower(trim($d)))->all();
        // Нужные строки сдвигаются вверх по порядку (значение, стиль, ссылка, высота), хвост — одним удалением: по строке
        // `removeRow` пересчитывает ссылки всей книги.
        $highest = $sheet->getHighestDataRow();
        $to = $headerRow + 1;
        for ($r = $headerRow + 1; $r <= $highest; $r++) {
            $dl = mb_strtolower(trim((string) $sheet->getCell([$dlCol, $r])->getValue()));
            $priced = isset($cars[$dl]) && $cars[$dl]->activeOfferList()->isNotEmpty();
            // Пустые строки и ушедшие в предложения по контрпредложению — вон, остальное — по галкам.
            if ($dl === '' || in_array($dl, $moved, true) || ($priced ? ! $keepPriced : ! $keepUnpriced)) {
                continue;
            }
            if ($to !== $r) {
                for ($c = 1; $c <= $lastCol; $c++) {
                    $from = $sheet->getCell([$c, $r]);
                    $cell = $sheet->getCell([$c, $to]);
                    $cell->setValueExplicit($from->getValue(), $from->getDataType());
                    $cell->setXfIndex($from->getXfIndex());
                    $cell->setHyperlink($from->hasHyperlink() ? clone $from->getHyperlink() : null);
                }
                $sheet->getRowDimension($to)->setRowHeight($sheet->getRowDimension($r)->getRowHeight());
            }
            $to++;
        }
        if ($to <= $highest) {
            $sheet->removeRow($to, $highest - $to + 1);
        }

        $clientCol = $this->column($sheet, $headerRow, $lastCol, 'предложение клиента');
        // В декабрьском файле Carcade колонки для нашей цены нет — встаёт последней, с шапкой как у соседних.
        if (! $clientCol) {
            $clientCol = ++$lastCol;
            $sheet->getCell([$clientCol, $headerRow])->setValue('Предложение клиента')->getStyle()->applyFromArray($sheet->getStyle([$dlCol, $headerRow])->exportArray());
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($clientCol))->setWidth(16);
        }
        $head = in_array('managers', $parts, true) ? ['Максимальная', 'Минимальная', ...$s->managers->map->name->all()] : [];
        $headStyle = $sheet->getStyle([$dlCol, $headerRow]);
        foreach ($head as $i => $title) {
            $col = $lastCol + 1 + $i;
            $cell = $sheet->getCell([$col, $headerRow]);
            $cell->setValue($title);
            $cell->getStyle()->applyFromArray($headStyle->exportArray());
            $cell->getStyle()->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::FILL);
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($col))->setWidth(14);
        }
        $last = $sheet->getHighestDataRow();
        for ($r = $headerRow + 1; $r <= $last; $r++) {
            $car = $cars[mb_strtolower(trim((string) $sheet->getCell([$dlCol, $r])->getValue()))] ?? null;
            if ($clientCol && $car?->price_final) {
                $sheet->getCell([$clientCol, $r])->setValue($car->price_final)->getStyle()->getNumberFormat()->setFormatCode(XlsxNumber::INT);
            }
            $offers = $car?->activeOfferList();
            $values = $head && $offers && $offers->isNotEmpty()
                ? [$offers->max('amount'), $offers->min('amount'), ...$s->managers->map(fn ($u) => $offers->firstWhere('user_id', $u->id)?->amount)->all()]
                : [];
            foreach ($values as $i => $v) {
                if ($v !== null) {
                    $sheet->getCell([$lastCol + 1 + $i, $r])->setValue($v)->getStyle()->getNumberFormat()->setFormatCode(XlsxNumber::INT);
                }
            }
        }
        $end = Coordinate::stringFromColumnIndex($lastCol + count($head));
        $sheet->setAutoFilter('A'.$headerRow.':'.$end.max($last, $headerRow));
        $sheet->freezePane('A'.($headerRow + 1));

        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    /** Упрощённая: один лист, две колонки — ДЛ и наша цена, только машины с ценой, по порядку файла. */
    public function short(Purchase $purchase, string $path): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Цены');
        $sheet->fromArray(['ДЛ', 'Наша цена'], null, 'A1');
        $sheet->getStyle('A1:B1')->getFont()->setBold(true);
        $rows = $purchase->cars()->whereDoesntHave('offer')->whereNotNull('price_final')->get()->sortBy(fn (Car $c) => mb_strtolower((string) $c->dl))->values()->map(fn (Car $c) => [$c->dl, $c->price_final])->all();
        if ($rows) {
            $sheet->fromArray($rows, null, 'A2');
            $sheet->getStyle('B2:B'.(count($rows) + 1))->getNumberFormat()->setFormatCode(XlsxNumber::INT);
        }
        $sheet->getColumnDimension('A')->setWidth(16);
        $sheet->getColumnDimension('B')->setWidth(14);
        $sheet->freezePane('A2');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    /** Номер колонки с таким заголовком в строке шапки (без учёта регистра и лишних пробелов), нет — null. */
    private function column(Worksheet $sheet, int $headerRow, int $lastCol, string $title): ?int
    {
        for ($c = 1; $c <= $lastCol; $c++) {
            $cell = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $sheet->getCell([$c, $headerRow])->getValue()) ?? ''));
            if ($cell === $title) {
                return $c;
            }
        }

        return null;
    }

    /** Первый видимый лист с колонкой «ДЛ» («Код предложения» в декабрьском файле) в первых десяти строках: [лист, строка заголовка, колонка ДЛ, последняя колонка]. */
    private function carsSheet(Spreadsheet $book): array
    {
        foreach ($book->getAllSheets() as $sheet) {
            if ($sheet->getSheetState() !== Worksheet::SHEETSTATE_VISIBLE) {
                continue;
            }
            $lastCol = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            for ($r = 1; $r <= min(10, $sheet->getHighestDataRow()); $r++) {
                for ($c = 1; $c <= $lastCol; $c++) {
                    $title = mb_strtolower(str_replace('ё', 'е', preg_replace('/\s+/u', ' ', (string) $sheet->getCell([$c, $r])->getValue()) ?? ''));
                    if (in_array(trim($title), ['дл', 'код предложения'], true)) {
                        $end = $lastCol;
                        while ($end > $c && trim((string) $sheet->getCell([$end, $r])->getValue()) === '') {
                            $end--;
                        }

                        return [$sheet, $r, $c, $end];
                    }
                }
            }
        }
        throw new RuntimeException('В файле поставщика нет колонки «ДЛ»');
    }

    /**
     * Таблицы для PDF: машины по тем же галкам; колонки менеджеров — по галке «managers».
     *
     * @return list<array{name:string, head:list<string>, rows:list<list<mixed>>}>
     */
    public function tables(Purchase $purchase, array $parts): array
    {
        $s = new OffersSummary($purchase);
        $s->cars->load(['settlement']);
        $car = fn (Car $c) => [$c->dl, $c->brand?->name ?? $c->brand_raw, $c->model?->name ?? $c->model_raw, $c->year, $c->kind->label(), $c->settlement?->name ?? $c->city, $c->price_listing ?? '', $c->price_final ?? ''];
        $managers = in_array('managers', $parts, true);
        $matrix = fn (Car $c) => $managers ? [
            ...$car($c), $c->activeOfferList()->max('amount') ?? '', $c->activeOfferList()->min('amount') ?? '',
            ...$s->managers->map(fn ($u) => $c->activeOfferList()->firstWhere('user_id', $u->id)?->amount ?? '')->all(),
        ] : $car($c);
        $matrixHead = $managers ? [...self::CAR, 'Максимальная', 'Минимальная', ...$s->managers->map->shortName()->all()] : self::CAR;
        $priced = in_array('priced', $parts, true);
        $unpriced = in_array('unpriced', $parts, true);
        $tables = [];
        if ($priced && $unpriced) {
            $tables[] = ['name' => 'Все', 'head' => $matrixHead, 'rows' => $s->cars->map($matrix)->all()];
        } elseif ($priced) {
            $tables[] = ['name' => 'С предложениями', 'head' => $matrixHead, 'rows' => $s->cars->filter(fn (Car $c) => $c->activeOfferList()->isNotEmpty())->map($matrix)->values()->all()];
        } elseif ($unpriced) {
            $tables[] = ['name' => 'Без предложений', 'head' => self::CAR, 'rows' => $s->unpriced()->map($car)->all()];
        }

        return $tables;
    }

    public function pdf(array $tables, Purchase $purchase, string $path): string
    {
        $pdf = Pdf::make('admin.purchases.offers-pdf', ['purchase' => $purchase, 'tables' => $tables], 'landscape');
        // dompdf держит кадр на каждую ячейку: две матрицы по 500 машин и 10 человек — полгигабайта.
        $limit = ini_get('memory_limit');
        ini_set('memory_limit', '1G');
        try {
            $pdf->render();
            $canvas = $pdf->getCanvas();
            $font = $pdf->getFontMetrics()->getFont('Onest');
            $canvas->page_text(34, $canvas->get_height() - 28, $purchase->title ?: $purchase->publicTitle(), $font, 7.5, [.5, .5, .5]);
            $canvas->page_text($canvas->get_width() - 60, $canvas->get_height() - 28, '{PAGE_NUM} / {PAGE_COUNT}', $font, 7.5, [.5, .5, .5]);
            file_put_contents($path, $pdf->output());
        } finally {
            // Обратно лимит опускается только ниже занятого: иначе PHP ругается, а воркер Octane живёт с 1G.
            unset($canvas, $pdf);
            gc_collect_cycles();
            if (memory_get_usage(true) < ini_parse_quantity($limit)) {
                ini_set('memory_limit', $limit);
            }
        }

        return $path;
    }
}

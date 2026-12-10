<?php

namespace App\Purchases;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/** Какие ячейки файла поставщика читать: первые строки (поиск шапки) или колонки таблицы без форматированного хвоста справа. */
final class ReadCells implements IReadFilter
{
    public function __construct(private ?int $rows = null, private ?int $columns = null) {}

    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        return ($this->rows === null || $row <= $this->rows)
            && ($this->columns === null || Coordinate::columnIndexFromString($columnAddress) <= $this->columns);
    }
}

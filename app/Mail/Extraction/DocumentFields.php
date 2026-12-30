<?php

namespace App\Mail\Extraction;

use App\Billing\WorkDays;
use App\Cars\Colors;
use App\Cars\Vin\VinText;
use App\Offers\Pricing;
use Illuminate\Support\Carbon;

/**
 * Поля машины из текста документа во вложении письма — то, что страховая в самом письме не пишет:
 * акт приёма-передачи и договор комиссии (таблица «Марка/модель | XCITE X-CROSS 8», госномер, цвет, год, VIN,
 * «назначает цену … 151 429,00»), оценка с торгов (БитАвто: колонки «Пробег, км  11405  КПП  АКПП»,
 * migtorg: «Год выпуска — 2014», «максимальное предложение … 151 429 руб.», SD-Assistance: «Номер дела/убытка»,
 * «Наивысшее предложение: 650000.00 руб.»).
 * Подпись и значение — в одной строке через «|», «—», «:» или широкий пробел; значение кончается там же;
 * таблица столбцами — по строке с VIN (`carRow`). Текст часто из OCR скана: VIN — `VinText` (контрольная цифра),
 * марка и модель — `ScanCar` (словарь, латиница вместо кириллицы, опечатки, VIN). VIN-заглушка «111…1» — не VIN.
 * Источник — `file`.
 */
final class DocumentFields
{
    private const MONTHS = ['январ' => 1, 'феврал' => 2, 'март' => 3, 'апрел' => 4, 'ма' => 5, 'июн' => 6, 'июл' => 7, 'август' => 8, 'сентябр' => 9, 'октябр' => 10, 'ноябр' => 11, 'декабр' => 12];

    /** @return array<string, array{value: mixed, source: string}> */
    public static function extract(string $text): array
    {
        $text = self::cyrillic(str_replace(["\u{00A0}", "\u{2007}", "\u{202F}", "\r"], [' ', ' ', ' ', ''], $text));
        if (trim($text) === '') {
            return [];
        }
        // VIN, слипшийся с моделью в ячейке таблицы («TOYOTA HIGHLANDERLVGEU76A4TG060116 Черный 2026 3.033.000,00», заявка Альфы
        // 0790/046/10760/26, 15.11.2026: строка с машиной не находилась, и оценочная заявки не читалась вовсе) — отдельным словом.
        $text = (string) preg_replace_callback('/(?<=[A-Za-zА-Яа-яЁё])([A-HJ-NPR-Z0-9]{17})(?![A-Za-z0-9])/u',
            fn ($m) => VinText::labelled($m[1]) ? ' '.$m[1] : $m[0], $text);
        $f = [];
        $put = function (string $field, mixed $value) use (&$f) {
            if ($value !== null && $value !== '' && ! isset($f[$field])) {
                $f[$field] = ['value' => $value, 'source' => 'file'];
            }
        };

        // Номер убытка — протокол торгов SD-Assistance «Номер дела/убытка: У-034-000264/26» (Энергогарант, 05.11.2026: в
        // письме и теме номера нет, только в протоколе).
        // Номер, разорванный переносом после дефиса («У-053-\n000522/26», протокол CarXbid FAW, 13.11.2026: черновик не
        // завёлся сам — номера убытка «не было»), склеивается.
        // Номер на строке под подписью (протокол CarXbid Howo 526343/2026, 30.12.2026) — в одну с ней.
        $joined = (string) preg_replace(['/(?<=[-–])[ \t]*\n[ \t]*(?=\d)/u', '/(Номер\s+дела\s*\/\s*убытка)[ \t]*:?[ \t]*\n[ \t]*(?=\S)/u'], ['', '$1: '], $text);
        foreach (self::values($joined, 'Номер\s+(?:дела\s*\/\s*)?убытка|Номер\s+дела') as $value) {
            if ($code = (new CodeMatcher)->findAll($value)[0] ?? null) {
                $put('code', $code);
                break;
            }
        }
        // «VN» — «VIN», где OCR потерял I (таблица-картинка Абсолюта, 22.12.2026).
        foreach (self::values($text, 'Идентификационный\s*номер(?:\s*\(VIN\))?|\bV[I1l]?N(?:\s+ТС)?\b|\bВИН\b') as $value) {
            if (preg_match(Patterns::VIN, mb_strtoupper($value), $m) && ($vin = VinText::labelled($m[0]))) {
                $put('vin', $vin);
                break;
            }
            if ($place = VinText::locate($value)) {
                $put('vin', $place['vin']);
                if ($place['vin']) {
                    break;
                }
            }
        }
        // Марка с моделью одной строкой (акт, договор), иначе «Марка» и «Модель» порознь (акт Альфы, ЭПТС: «Марка HONDA»,
        // «Коммерческое наименование CR-V» или «GEELY EX5 EM-i» — с маркой внутри).
        foreach (self::values($text, '(?:Марка\s*\/\s*модель|Марка,\s*модель|Марка\s+и\s+модель)(?:\s+ТС)?|Наименование\s+ТС') as $car) {
            if ($found = ScanCar::of($car)) {
                $put('brand', $found['brand']);
                $put('model', $found['model']);
                break;
            }
        }
        self::carRow($text, $f, $put);
        // Таблица прочлась столбцами (повёрнутый скан): число стоит в одной строке с подписью «Стоимость … п.1.8»
        // («Подпись 4209900 с п.1.8, руб. соответствии Стоимость в»).
        if (! isset($f['value']) && self::priced($text)) {
            foreach (preg_split('/\n/u', $text) as $line) {
                if (preg_match('/стоимост|п\.\s*1\.8/iu', $line) && preg_match('/(?<![\d.,\-\/])(\d{5,9})(?![\d.,\-\/])/u', $line, $m) && (int) $m[1] >= 10_000) {
                    $put('value', (int) $m[1]);
                    break;
                }
            }
        }
        // ЭПТС кузова на чужом шасси (18.11.2026, 5991/046/00482/26 — фургон «АвтоМаш»): «Марка: Отсутствует», модель —
        // «Коммерческое наименование 2834NJ», марка — базового ТС («Марка базового ТС (шасси) ГАЗ») или по VIN шасси (X96 — ГАЗ).
        // Прежде «Отсутствует 2834NJ» давало марку «2834Nj».
        // Подпись «Марка» OCR бывает читает латиницей («Мapka»), «наименование» — с «й» — тогда хватает коммерческого наименования.
        $mark = self::values($text, 'Марка(?:\s+ТС)?')[0] ?? null;
        if ($mark !== null && preg_match('/^(?:отсутствует|нет|не\s+указан\w*|[—–-]+)$/iu', $mark)) {
            $mark = null;
        }
        if (! isset($f['brand']) && $mark === null) {
            $trade = self::values($text, 'Коммерческ\w*\s*на\w{0,2}менование')[0] ?? null;
            $base = self::values($text, 'Марка\s*базового\s*ТС(?:\s*\(шасси\))?')[0] ?? null;
            foreach ($base ? [] : self::values($text, 'Идентификационный\s*номер\s*базового\s*ТС|Номер\s*шасси(?:\s*\(рамы\))?') as $value) {
                if (preg_match(Patterns::VIN, mb_strtoupper($value), $m) && ($car = ScanCar::carOfVin($m[0]))) {
                    $base = $car['brand']->name;
                    break;
                }
            }
            if (! isset($f['brand']) && $base && $trade && ($found = ScanCar::of($base.' '.$trade))) {
                $put('brand', $found['brand']);
                $put('model', $found['model']);
            }
        }
        if (! isset($f['brand']) && $mark !== null) {
            $model = self::values($text, 'Модель(?:,\s*модификация)?(?:\s+ТС)?|Коммерческое\s+наименование')[0] ?? '';
            if ($found = ScanCar::of(str_starts_with(mb_strtolower($model), mb_strtolower($mark)) ? $model : $mark.' '.$model)) {
                $put('brand', $found['brand']);
                $put('model', $found['model']);
            }
        }
        // Марку так и не прочли — по VIN: память базы или декодер (`ScanCar::carOfVin`).
        if (! isset($f['brand']) && isset($f['vin']) && ($car = ScanCar::carOfVin($f['vin']['value']))) {
            $put('brand', $car['brand']->name);
            $put('model', $car['model']);
        }
        foreach (self::values($text, 'Государственный\s+регистрационный\s+знак|Регистрац\w*\.?\s*знак|Гос\.?\s*(?:рег\.?\s*)?(?:номер|знак)|\bг\/н\b') as $value) {
            if (preg_match(Patterns::PLATE_SPACED, mb_strtoupper($value), $m)) {
                $put('plate', Patterns::plateKey($m[0]));
                break;
            }
        }
        // Документы ТС для ДКП (19.10.2026, владелец: «почему не спарсился ПТС, он же в договоре комиссии»): «Паспорт ТС |
        // 164301059905697», «ПТС (электронный) серия: …», «Свидетельство о регистрации транспортного средства | 99 58 458318».
        $put('pts', self::pts($text));
        $put('sts', self::sts($text));
        foreach (self::values($text, 'Год\s*выпуска|Год\s*изготовления') as $value) {
            if (preg_match('/\b('.Patterns::YEAR.')\b/u', $value, $m)) {
                $put('year', (int) $m[1]);
                break;
            }
        }
        foreach (self::values($text, 'Цвет(?:\s+(?:кузова|автомобиля))?') as $value) {
            // Цвет — по словарю (`Colors`): «автомобиля», «Год» — соседние подписи шапки, «Черый» — опечатка OCR.
            if ($color = Colors::normalize($value)) {
                $put('color', $color);
                break;
            }
        }
        foreach (self::values($text, 'Пробег(?:,?\s*км)?') as $value) {
            if (($km = CarWords::digits($value)) && $km < 3_000_000) {
                $put('mileage', $km);
                break;
            }
        }
        $put('transmission', CarWords::transmission(self::values($text, 'КПП|Коробка\s+передач|Тип\s+КПП')[0] ?? null));
        $put('drive', CarWords::drive(self::values($text, 'Привод')[0] ?? null));
        $put('fuel', CarWords::fuel(self::values($text, 'Тип\s+двигателя|Вид\s+топлива|Топливо')[0] ?? null));
        $put('engine_volume', CarWords::cc(self::values($text, 'V\s*объ[её]м,?\s*л\.?|Объ[её]м\s+двигателя(?:,\s*(?:л|см3|куб\.?\s*см)\.?)?')[0] ?? null));
        $power = CarWords::digits(self::values($text, 'Мощность(?:\s+двигателя)?(?:,\s*л\.?\s*с\.?)?')[0] ?? null);
        $put('engine_power', $power && $power < 2000 ? $power : null);
        // В (Э)ПТС «Город …» — адрес завода-изготовителя или собственника, а не где стоит машина (18.11.2026: фургон «АвтоМаш»
        // встал «Нижний Новгород» по адресу завода).
        $city = preg_match('/паспорт\w*\s*транспортн\w*\s*средств/iu', $text) ? null : (self::values($text, '\bГород')[0] ?? null);
        $put('city', $city ? trim((string) preg_replace('/^г\.?\s+/u', '', $city)) : null);
        $put('floor_price', self::price($text));
        $put('binding_until', self::binding($text));

        return $f;
    }

    /**
     * Таблица столбцами — «Заявка на Приёмку/Выдачу» Альфы: шапка «Марка ТС | Модель | VIN ТС | Цвет | Год выпуска»,
     * под ней строка значений. Строка с VIN и есть строка машины: слева марка с моделью, справа цвет и год. Документ
     * с разными VIN (реестр, акт по нескольким ТС) — не про одну машину, строку не берём.
     */
    private static function carRow(string $text, array $f, \Closure $put): void
    {
        $lines = preg_split('/\n/u', $text) ?: [];
        $rows = [];
        foreach ($lines as $n => $line) {
            if ($place = VinText::locate($line)) {
                $rows[] = $place + ['line' => $n];
            }
        }
        // Таблица со столбцом «VIN ТС», а производитель VIN нам незнаком («X2F…» — Форд Соллерс, такой ТС у нас ещё не
        // было): одна строка по форме VIN в этой таблице и есть VIN, как с подписью рядом (`VinText::labelled`).
        if (! array_filter(array_column($rows, 'vin')) && preg_match('/\bVIN\s*T[CС]\b/u', $text)) {
            $found = [];
            foreach ($lines as $n => $line) {
                foreach (preg_match_all(Patterns::VIN, mb_strtoupper($line), $m) ? $m[0] : [] as $token) {
                    if ($vin = VinText::labelled($token)) {
                        $at = mb_strpos(mb_strtoupper($line), $token);
                        $found[$vin] = ['vin' => $vin, 'before' => mb_substr($line, 0, $at), 'after' => mb_substr($line, $at + 17), 'line' => $n];
                    }
                }
            }
            if (count($found) === 1) {
                $rows = array_values($found);
            }
        }
        if (! $rows || count(array_unique(array_filter(array_column($rows, 'vin')))) > 1) {
            return;
        }
        // Строка с прочитанным VIN; VIN не прочёлся — та «почти VIN», слева от которой машина: шапка «Марка ТС
        // модификация VIN ТС Цвет» тоже похожа на строку с VIN, но марки в ней нет.
        $vins = array_values(array_filter($rows, fn ($r) => $r['vin']));
        $row = $vins[0] ?? collect($rows)->first(fn ($r) => ScanCar::of($r['before'])) ?? $rows[0];
        $put('vin', $row['vin']);
        $after = $row['after'];
        if (! isset($f['brand'])) {
            // Слева от VIN; пусто — строка над ним: акт, где OCR потерял подписи серых ячеек («EXEED VX» строкой выше),
            // или заявка, где VIN в ячейке опустился ниже марки («FORLAND 27772A белый 2024 …», VIN строкой ниже),
            // или под ним, где ниже опустилась марка («омода S5 стр. 10»). Марка с моделью — первые слова той строки,
            // цвет и год — из её остатка.
            $found = ScanCar::of($row['before']);
            foreach ([-1, -2, -3, 1, 2] as $step) {
                if ($found || trim($row['before'], " \t|") !== '' || ! isset($lines[$row['line'] + $step])) {
                    continue;
                }
                $words = preg_split('/\s+/u', trim($lines[$row['line'] + $step]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if ($words && ($found = ScanCar::of(implode(' ', array_slice($words, 0, 3))))) {
                    $after .= ' '.implode(' ', array_slice($words, 1));
                }
            }
            if ($found) {
                $put('brand', $found['brand']);
                $put('model', $found['model']);
            }
        }
        // Ячейки строки машины OCR разносит и по строкам: цвет, год и стоимость строкой над VIN или под ним
        // («многоцветный 2021 707.000,00», ниже «Форд транзит», ещё ниже VIN). Справа от VIN года нет — берём ближайшую
        // соседнюю строку значений таблицы: год отдельным словом и рядом стоимость с копейками или цвет из словаря.
        // Дата договора («от 24 августа 2023 г.»), масса «2000Kr», код модели «CC2030BV22B» такой строкой не станут.
        $year = '/(?<![\d.,\/])('.Patterns::YEAR.')(?![\d.,\/])/u';
        if (! preg_match($year, $after)) {
            foreach ([-1, 1, -2, 2, -3] as $step) {
                $near = $lines[$row['line'] + $step] ?? null;
                $cells = $near === null ? [] : (preg_split('/[\s|]+/u', trim($near), -1, PREG_SPLIT_NO_EMPTY) ?: []);
                $hasYear = (bool) array_filter($cells, fn ($c) => preg_match('/^(?:'.Patterns::YEAR.')$/', $c));
                $hasPrice = (bool) preg_match('/(?<![\d.,])\d{1,3}(?:[. ]\d{3}){1,3},\d{2}(?![\d])/u', (string) $near);
                $hasColor = (bool) array_filter($cells, fn ($c) => preg_match('/^[А-Яа-яЁё\-]{3,}$/u', $c) && Colors::normalize($c));
                if ($hasYear && ($hasPrice || $hasColor)) {
                    $after .= ' '.$near;
                    break;
                }
            }
        }
        // Цвет — первое слово справа от VIN, которое знает словарь (с соседним «металлик», «перламутр»).
        $words = preg_split('/[\s|]+/u', trim($after), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $i => $word) {
            if (preg_match('/^[А-Яа-яЁё\-]{3,}$/u', $word) && ($color = Colors::normalize($word.' '.($words[$i + 1] ?? '')) ?? Colors::normalize($word))) {
                $put('color', $color);
                break;
            }
        }
        if (preg_match($year, $after, $m)) {
            $put('year', (int) $m[1]);
        }
        // Стоимость столбцом заявки Альфы «1.477.000,00» или «1 477 000,00»; парковке её подставляет только человек в «✨».
        // Сумма — с точками-тысячами или с копейками: «8 903 728 61 57» и «996 490 34 15» — телефоны, не цена.
        if (preg_match('/(?<![\d.,])(\d{1,3}(?:\.\d{3}){1,3}(?:,\d{2})?|\d{1,3}(?: \d{3}){1,3},\d{2})(?![\d.])/u', $after, $m) && ($n = (int) preg_replace('/\D/', '', preg_replace('/,\d{2}$/', '', $m[1]))) >= 10_000) {
            $put('value', $n);
        }
        // Без разделителей («TANK 300 LGWF… серый 2023 1602000 Краснопутиловская», 12.10.2026) — только в документе со
        // столбцом стоимости («Стоимость в соответствии с п.1.8»): число сразу за годом. Телефоны длиннее (10–11 цифр).
        if (self::priced($text) && preg_match('/(?<![\d.,\/])(?:'.Patterns::YEAR.')\s+(\d{5,9})(?![\d.,\-])/u', $after, $m) && (int) $m[1] >= 10_000) {
            $put('value', (int) $m[1]);
        }
    }

    /**
     * Дата документа — заявки («Заявка на Приемку/Выдачу Товара № … от «23» октября 2026 года», «от 23.10.2026»): на этот день
     * верна его оценочная (`Offers\Valuations`). Месяц OCR потерял («от «23»1_2026») — даты нет, берут дату письма.
     */
    public static function dated(string $text): ?Carbon
    {
        $text = str_replace(["\u{00A0}", '«', '»', '"', '“', '”'], ' ', $text);
        // Первая «от …» — часто дата договора, к которому приложение («к договору Е240020/06/03/22 от «16» февраля 2022 г.»):
        // сначала — дата после слова «Заявка».
        if (preg_match('/Заявк\S*[^\n]{0,120}?(\bот\s+\d[^\n]{0,30})/iu', $text, $z)) {
            $text = $z[1];
        }
        if (preg_match('/\bот\s+(\d{1,2})\s*\.\s*(\d{1,2})\s*\.\s*(20\d{2})/u', $text, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/\bот\s+(\d{1,2})\s+([а-яё]+)\s+(20\d{2})/iu', $text, $m)) {
            $word = mb_strtolower($m[2]);
            $mo = collect(self::MONTHS)->first(fn ($n, $root) => str_starts_with($word, $root) && ($root !== 'ма' || str_starts_with($word, 'мая') || $word === 'май'));
            [$d, $y] = [(int) $m[1], (int) $m[3]];
        }
        if (empty($mo) || ! checkdate($mo, $d, $y)) {
            return null;
        }

        return Carbon::create($y, $mo, $d, 0, 0, 0, 'Europe/Moscow');
    }

    /**
     * Документ — заявка поставщика на приём или выдачу (своя оценочная поставщика), а не акт: акт несёт оценочную из нашей же
     * карточки, и подписанный, вернувшийся позже, выдал бы старую сумму за свежую (`Offers\Valuations`).
     */
    public static function isRequest(string $text): bool
    {
        return self::priced($text) || (bool) preg_match('/Заявк\S*\s+на\s+(?:при[её]м|выдач)/iu', $text);
    }

    /** В документе есть столбец стоимости — заявка Альфы «Стоимость в соответствии с п.1.8, руб.». */
    private static function priced(string $text): bool
    {
        return (bool) preg_match('/стоимост\S*\s+в\s+соответстви|п\.\s*1\.8/iu', $text);
    }

    /**
     * OCR путает кириллицу с похожей латиницей и греческим: «Мapka», «cтp.», «ΠTC», номер «X 559 CB 797». Слово, где
     * кириллица смешана с чужими буквами, и номер по форме — в кириллицу; чисто латинские слова (марка, VIN) не трогаем.
     */
    private static function cyrillic(string $text): string
    {
        $map = ['A' => 'А', 'a' => 'а', 'B' => 'В', 'C' => 'С', 'c' => 'с', 'E' => 'Е', 'e' => 'е', 'H' => 'Н', 'K' => 'К', 'k' => 'к', 'M' => 'М', 'O' => 'О', 'o' => 'о', 'P' => 'Р', 'p' => 'р', 'T' => 'Т', 'X' => 'Х', 'x' => 'х', 'Y' => 'У', 'y' => 'у', 'Π' => 'П', 'Φ' => 'Ф', 'Λ' => 'Л', 'Γ' => 'Г', 'Δ' => 'Д', 'Ω' => 'О', 'Ρ' => 'Р', 'Τ' => 'Т', 'Ν' => 'Н', 'Μ' => 'М', 'Κ' => 'К', 'Α' => 'А', 'Β' => 'В', 'Ε' => 'Е', 'Χ' => 'Х', 'Ο' => 'О'];
        $text = (string) preg_replace_callback('/[\p{L}]+/u', fn ($m) => preg_match('/\p{Cyrillic}/u', $m[0]) && preg_match('/[^\p{Cyrillic}]/u', $m[0]) ? strtr($m[0], $map) : $m[0], $text);

        return (string) preg_replace_callback('/\b[ABEKMHOPCTYX]\s?\d{3}\s?[ABEKMHOPCTYX]{2}\s?\d{2,3}\b/u', fn ($m) => strtr($m[0], $map), $text);
    }

    /**
     * Значения после подписи: «Подпись | значение», «Подпись — значение», «Подпись: значение», колонки через
     * два пробела и больше. Значение — до конца ячейки, следующей колонки или строки.
     *
     * @return list<string>
     */
    private static function values(string $text, string $label): array
    {
        preg_match_all('/(?:^|[|\s])(?:'.$label.')[ \t]*(?:[:|—–][ \t]*|[ \t]{2,}|[ \t])([^|\n]+?)(?=[ \t]{2,}|[ \t]*\||[ \t]*\n|$)/umi', $text, $m);

        return array_values(array_filter(array_map(fn ($v) => mb_trim($v, " \t:—–-"), $m[1]), fn ($v) => $v !== ''));
    }

    /**
     * (Э)ПТС: 15 цифр электронного или «77 ТТ 123456» бумажного — после подписи «Паспорт ТС», «ПТС», «ЭПТС». OCR СТС (04.12.2026,
     * 11 договоров стояли без ПТС, хотя он в СТС): «Паспорт TC» латиницей, «Hacnopr TC.», 15 цифр с пробелом («1643 02051596860»),
     * «0» вместо «О» в серии («77У0 711392»).
     */
    public static function pts(string $text): ?string
    {
        $label = '[ПH][аa][сc][пn][оo][рp][тtr]\s+(?:[ТT][СC]|транспортного\s+средства)|Электронный\s+паспорт(?:\s+ТС)?|\bЭ?ПТС\b';
        if (! preg_match('/(?:'.$label.')[^\d\n]{0,40}?(\d(?:[ \t]?\d){14}(?!\d)|\d{2}[ \t]?(?=\d?[А-ЯЁA-Z])[А-ЯЁA-Z0-9]{2}[ \t]?№?[ \t]?\d{6}(?!\d))/u', $text, $m)) {
            return null;
        }
        if (preg_match('/^\d{15}$/', $digits = (string) preg_replace('/\s+/', '', $m[1]))) {
            return $digits;
        }
        preg_match('/^(\d{2})\s?(\S{2})\s?№?\s?(\d{6})$/u', mb_strtoupper($m[1]), $p);

        return $p[1].' '.strtr($p[2], ['0' => 'О', 'A' => 'А', 'B' => 'В', 'C' => 'С', 'E' => 'Е', 'H' => 'Н', 'K' => 'К', 'M' => 'М', 'O' => 'О', 'P' => 'Р', 'T' => 'Т', 'X' => 'Х', 'Y' => 'У']).' '.$p[3];
    }

    /**
     * Собственник с оборота СТС (04.12.2026, владелец: «прописка продавца из СТС»): ФИО кириллицей и адрес из строк «Субъект РФ»,
     * «Населённый пункт», «Улица», дом, «Корпус», «Квартира». OCR оборота кривой («Улуца», «ΔоM 24», цифры вместо города) —
     * берётся только то, где есть слова кириллицей или номер; это подсказка в пустое поле, проверяет сотрудник с документом рядом.
     *
     * @return array{name: ?string, address: ?string}|null
     */
    public static function stsOwner(string $text): ?array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text)), fn ($l) => $l !== ''));
        $at = null;
        foreach ($lines as $i => $l) {
            if (preg_match('/[сc][оo][бb]?[сc][тt][вb][еe][нn]+[иi][кk]\s*\(/ui', $l)) {
                $at = $i;
                break;
            }
        }
        if ($at === null) {
            return null;
        }
        // Слово с кириллицей («г», «ул», «Стачек») — латинские двойники букв в нём кириллицей («Lихaчeva» → «Lихачеvа»); номер — как есть.
        $fix = fn (string $w) => preg_match('/[А-Яа-яЁё]/u', $w) ? strtr($w, ['a' => 'а', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'c' => 'с', 'x' => 'х', 'y' => 'у', 'A' => 'А', 'E' => 'Е', 'O' => 'О', 'P' => 'Р', 'C' => 'С', 'X' => 'Х', 'K' => 'К', 'M' => 'М', 'H' => 'Н', 'T' => 'Т', 'B' => 'В']) : $w;
        $words = fn (string $s) => trim(implode(' ', array_map($fix, array_filter(preg_split('/\s+/u', $s), fn ($w) => preg_match('/[А-Яа-яЁё]/u', $w) || preg_match('/^\d+[А-Яа-яЁё\/-]*$/u', $w)))), " ,.\t");
        $name = [];
        $parts = ['region' => null, 'city' => null, 'street' => null, 'house' => null, 'block' => null, 'flat' => null];
        $region = false;
        foreach (array_slice($lines, $at + 1, 24) as $l) {
            if (preg_match('/собые\s+отметк|код\s+подразд/ui', $l)) {
                break;
            }
            if ($region) {
                $parts['region'] = $words($l) ?: null;
                $region = false;
            } elseif (preg_match('/(?:Субъект|Российской\s+Федерации)(.*)$/ui', $l, $m)) {
                $rest = $words((string) preg_replace('/^.*Федерации/ui', '', $l));
                $rest !== '' && ! preg_match('/^\d+$/', $rest) ? $parts['region'] = $rest : $region = true;
            } elseif (preg_match('/пункт\w*(.*)$/ui', $l, $m)) {
                // Город — только словами: цифры в этой строке — мусор OCR с соседней графы («599562 88 66»).
                $parts['city'] = trim((string) preg_replace('/(?<!\S)\d[\d\/-]*(?!\S)/u', '', $words($m[1])), ' ,') ?: null;
            } elseif (preg_match('/^У[лn][иiу]?[цц][аa]\s*(.*)$/ui', $l, $m)) {
                $parts['street'] = $words($m[1]) ?: null;
            } elseif (preg_match('/^Корпус\S*\s*(.*)$/ui', $l, $m)) {
                $parts['block'] = $words($m[1]) ?: null;
            } elseif (preg_match('/^Квартир\S*\s*(.*)$/ui', $l, $m)) {
                $parts['flat'] = trim($m[1]) !== '' ? trim($m[1]) : null;
            } elseif ($parts['street'] && ! $parts['house'] && preg_match('/^(?:\S{0,2}[оo][мmM]\.?\s*)?(\d+[А-Яа-яЁё\/-]*)$/u', $l, $m)) {
                $parts['house'] = $m[1];
            } elseif (! $parts['region'] && ! $region && count($name) < 3 && preg_match('/^[А-ЯЁ][А-ЯЁ-]+\.?$/u', $l)) {
                $name[] = mb_convert_case(rtrim($l, '.'), MB_CASE_TITLE);
            }
        }
        $address = implode(', ', array_filter([
            $parts['region'], $parts['city'], $parts['street'],
            $parts['house'] ? 'д. '.$parts['house'] : null, $parts['block'] ? 'корп. '.$parts['block'] : null, $parts['flat'] ? 'кв. '.$parts['flat'] : null,
        ]));
        // Без улицы и дома это не адрес прописки.
        $address = $parts['street'] && $parts['house'] ? $address : null;

        return ($name || $address) ? ['name' => $name ? implode(' ', $name) : null, 'address' => $address] : null;
    }

    /** СТС: «99 58 458318» после «Свидетельство о регистрации (ТС)» или «СТС». */
    public static function sts(string $text): ?string
    {
        if (! preg_match('/(?:Свидетельств\w*\s+о\s+регистрации(?:\s+(?:ТС|транспортного\s+средства))?|\bСТС\b)[^\d\n]{0,40}?(\d{2}\s?(?:\d{2}|[А-ЯЁA-Z]{2})\s?№?\s?\d{6})\b/u', $text, $m)) {
            return null;
        }

        return (string) preg_replace('/^(\d{2})\s?(\d{2}|[А-ЯЁA-Z]{2})\s?№?\s?(\d{6})$/u', '$1 $2 $3', mb_strtoupper($m[1]));
    }

    /** Цена: «назначает цену … 151 429,00 (сто …)», «Стоимость поврежденного ТС … составляет 260 000,00», «Максимальная ставка: 1259990 руб.», «максимальное предложение … 151 429 руб.», «Наивысшее предложение: 650000.00 руб.». */
    private static function price(string $text): ?int
    {
        foreach ([
            '/назначает\s+цену[^0-9]{0,80}?(\d[\d ]{2,})(?:,\d{2})?/ui',
            // Соглашение Совкомбанка (07.11.2026, 641546/2026): «Стоимость поврежденного транспортного средства, указанного в п. 1
            // настоящего Соглашения, составляет 260 000,00» — «в размере 880 000» там же — выплата, не цена.
            '/стоимость\s+поврежд\w+\s+(?:транспортн\w+\s+средств\w*|ТС)[^\n]{0,100}?составляет\s+(\d[\d ]{2,})(?:,\d{2})?/ui',
            // SD-Assistance: «Наивысшее предложение: 650000.00 руб.» — копейки и через точку.
            '/(?:максимальн(?:ая\s+ставка|ое\s+предложение)|наивысшее\s+предложение)[^0-9]{0,120}?(\d[\d ]{3,})\s*(?:[.,]\d{2})?\s*(?:руб|р\.|₽)/uis',
        ] as $pattern) {
            if (preg_match($pattern, $text, $m) && ($n = CarWords::digits($m[1])) && $n >= Pricing::MIN) {
                return $n;
            }
        }

        return null;
    }

    /**
     * Срок обязывающего предложения — до когда покупатель торгов держит цену (19.10.2026, `Offers\Binding`), «Y-m-d H:i»
     * по Москве. Явная дата — конец дня: Мигторг «Срок действия предложения покупателя 30 календарных дней … до 1 октября
     * 2026», БитАвто «Срок действия предложения до 16.10.2026 включительно». Днями — от окончания торгов с его временем:
     * CarXbid и SD-Assistance «Срок обязывающего предложения: 60 дней» (число бывает строкой ниже) и «Окончание торгов:
     * 2026-09-02 16:00:00» / «13.02.2026 16:00:00»; рабочие дни — без выходных.
     */
    public static function binding(string $text): ?string
    {
        if (preg_match('/срок\s+действия\s+предложения[^\n]{0,160}?\bдо\s+(\d{1,2})[.\s]+(\d{1,2}|[а-я]+)[.\s]+(\d{4})/ui', $text, $m)
            && ($day = self::date((int) $m[1], $m[2], (int) $m[3]))) {
            return $day.' 23:59';
        }
        if (! preg_match('/срок\s+обязывающего\s+предложения\s*:?\s*(\d{1,3})\s*(рабоч)?\S*\s*дн/ui', $text, $d)
            || ! ($end = self::auctionEnd($text))) {
            return null;
        }
        $at = ! empty($d[2]) ? WorkDays::add($end, (int) $d[1]) : $end->addDays((int) $d[1]);

        return $at->format('Y-m-d H:i');
    }

    /** «Окончание торгов: 2026-09-02 16:00:00», «13.02.2026 16:00:00», «— 16:00 01.09.2026». */
    private static function auctionEnd(string $text): ?Carbon
    {
        if (! preg_match('/окончание\s+торгов\s*[:—–-]?\s*([^\n]{6,40})/ui', $text, $m)) {
            return null;
        }
        $s = $m[1];
        $time = preg_match('/(\d{1,2}):(\d{2})/u', $s, $t) ? sprintf('%02d:%02d', $t[1], $t[2]) : '23:59';
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})/u', $s, $x)) {
            $day = self::date((int) $x[3], $x[2], (int) $x[1]);
        } elseif (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})/u', $s, $x)) {
            $day = self::date((int) $x[1], $x[2], (int) $x[3]);
        }

        return ! empty($day) ? Carbon::parse("{$day} {$time}", 'Europe/Moscow') : null;
    }

    /** День «Y-m-d» из числа, месяца цифрой или словом («октября») и года; невозможная дата — null. */
    private static function date(int $day, string $month, int $year): ?string
    {
        $n = ctype_digit($month) ? (int) $month : null;
        foreach (self::MONTHS as $stem => $i) {
            if ($n === null && str_starts_with(mb_strtolower($month), $stem)) {
                $n = $i;
            }
        }

        return $n && checkdate($n, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $n, $day) : null;
    }
}

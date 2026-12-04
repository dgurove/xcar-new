<?php

namespace App\Billing\Requisites;

/**
 * Реквизиты из текста карточки организации (30.11.2026, владелец: «распознание как у паспорта… подумай, как надёжно»). Текст —
 * слой PDF и Word (точный) или OCR фото (`DocumentText`, ячейки строки таблицы — через три пробела). Подписи OCR портит
 * («ИНН» → «HHH», «КПП» → «KIP», «БИК» → «БНК»), поэтому числа узнаются прежде всего по виду и ключу (`Checksum`): 10/12 цифр с
 * сошедшимся ключом — ИНН, 13/15 — ОГРН(ИП), 9 с «04» — БИК, 20 с «301» — корр., 20 с «40» — счёт, сошедшийся с БИК; подпись
 * нужна, чтобы откинуть чужое (ОКПО, ИНН и КПП банка, телефон) и узнать текст (название, адрес, банк, руководитель).
 * Обособленное подразделение — после своей строки: его КПП и адрес не берём. Итог — поле → значение и `checked` (ключ сошёлся).
 */
final class CardText
{
    /** Латиница и греческий, похожие на кириллицу: OCR путает их в подписях и названиях. */
    private const LOOKALIKE = ['A' => 'А', 'B' => 'В', 'C' => 'С', 'E' => 'Е', 'H' => 'Н', 'K' => 'К', 'M' => 'М', 'O' => 'О', 'P' => 'Р', 'T' => 'Т', 'X' => 'Х', 'Y' => 'У',
        'a' => 'а', 'c' => 'с', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'x' => 'х', 'y' => 'у', 'Α' => 'А', 'Β' => 'В', 'Ε' => 'Е', 'Η' => 'Н', 'Κ' => 'К', 'Μ' => 'М', 'Ο' => 'О',
        'Ρ' => 'Р', 'Τ' => 'Т', 'Χ' => 'Х', 'ο' => 'о'];

    /** Подписи, после которых число — не реквизит организации. */
    private const FOREIGN = '/окпо|окв[эе]д|окато|октмо|огуо|окогу|окфс|окопф|тел|факс|моб|инн\s*банк|кпп\s*банк|бик\s*банк\s*получ|паспорт/u';

    /** @return array{fields: array<string, string>, checked: list<string>} */
    public static function parse(string $text): array
    {
        $lines = self::lines($text);
        $nums = ['inn' => [], 'ogrn' => [], 'bik' => [], 'kpp' => [], 'account' => [], 'corr' => []];
        $fields = [];
        $branch = false;
        foreach ($lines as $i => $line) {
            // Обособленное подразделение (своя постановка на учёт): его КПП и адрес — не организации.
            if (preg_match('/обособлен|филиал\s+(?!.*банк)|подразделени/u', self::norm($line))) {
                $branch = true;
            }
            // Подпись строкой выше без своих цифр («ОКПО» / «43578063»): число без своей подписи относится к ней.
            $above = $i > 0 && ! preg_match('/\d{6,}/', $lines[$i - 1]) ? self::norm($lines[$i - 1]) : '';
            // Таблица: подписи строкой, числа строкой ниже по столбцам (04.12.2026, ИП Мирзаев: «ИНН ОГРНИП ОКПО ОКАТО ОКТМО» —
            // из-за «ОКПО» в строке подписей выбрасывались и ИНН с ОГРНИП, а ИНН банка из «Расчетный счет ИНН КПП» вставал своим).
            if ($table = self::table($line, $above)) {
                $bankCols = false;
                foreach ($table as [$label, $value]) {
                    // ИНН и КПП правее банка, счёта или БИК («Расчетный счет | ИНН | КПП») — банка; левее («ИНН | КПП | Р/с | БИК») — свои.
                    $bankCols = $bankCols || preg_match('/банк|бик|сч[её]т|корр|р\/?\s*с\b/u', $label);
                    if (preg_match(self::FOREIGN, $label) || ($bankCols && preg_match('/инн|кпп/u', $label))) {
                        continue;
                    }
                    foreach (self::numbers($value) as $n) {
                        self::classify($n, $label, $branch, $nums);
                    }
                }

                continue;
            }
            foreach (self::cells($line) as $cell) {
                $plain = self::norm($cell['label']);
                if (preg_match(self::FOREIGN, trim($plain) !== '' ? $plain : $above)) {
                    continue;
                }
                foreach (self::numbers($cell['value']) as $n) {
                    self::classify($n, $plain, $branch, $nums);
                }
            }
        }
        $checked = [];
        // Числовые ключи PHP делает числами: обратно в строку (ведущие нули БИК и так строкой).
        $pick = fn (string $kind) => $nums[$kind] ? (string) array_key_first($nums[$kind]) : null;
        if ($inn = $pick('inn')) {
            $fields['inn'] = $inn;
            $checked[] = 'inn';
        }
        if ($ogrn = $pick('ogrn')) {
            $fields['ogrn'] = $ogrn;
            $checked[] = 'ogrn';
        }
        if ($kpp = $pick('kpp')) {
            $fields['kpp'] = $kpp;
        }
        $bik = $pick('bik');
        // Счета без БИК не проверить: тогда счёт — единственный 20-значный «40…», корр. — «301…»; с БИК — только сошедшиеся.
        if ($bik) {
            $fields['bik'] = $bik;
            foreach (array_keys($nums['account']) as $a) {
                if ($fixed = Checksum::repair((string) $a, fn ($v) => Checksum::account($v, $bik))) {
                    $fields['account'] = $fixed;
                    $checked[] = 'account';
                    break;
                }
            }
            foreach (array_keys($nums['corr']) as $c) {
                if ($fixed = Checksum::repair((string) $c, fn ($v) => Checksum::corr($v, $bik))) {
                    $fields['corr_account'] = $fixed;
                    $checked[] = 'corr_account';
                    break;
                }
            }
        } else {
            count($nums['account']) === 1 && $fields['account'] = $pick('account');
            count($nums['corr']) === 1 && $fields['corr_account'] = $pick('corr');
        }
        foreach (['name' => self::name($lines), 'legal_address' => self::address($lines), 'director' => self::director($lines), 'bank_name' => self::bank($lines)] as $k => $v) {
            if ($v !== null) {
                $fields[$k] = $v;
            }
        }

        return ['fields' => $fields, 'checked' => $checked];
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        $text = str_replace(["\r", "\u{00A0}", '|'], ['', ' ', '   '], $text);

        return array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => $l !== ''));
    }

    /**
     * Ячейки строки: «подпись   значение» (OCR — три пробела, Word — «|»), «подпись: значение»; у каждой ячейки со значением —
     * ближайшая подпись слева.
     *
     * @return list<array{label: string, value: string}>
     */
    private static function cells(string $line): array
    {
        $parts = preg_split('/\s{3,}|\t+/u', $line) ?: [$line];
        $out = [];
        $label = '';
        foreach ($parts as $part) {
            if (preg_match('/^([^:\d]{2,60}):\s*(.*)$/u', $part, $m)) {
                $out[] = ['label' => $m[1], 'value' => $m[2]];
                $label = $m[1];

                continue;
            }
            if (! preg_match('/\d/', $part)) {
                $label = $part;

                continue;
            }
            // «ИНН 9723098379» одной ячейкой: подпись — текст до первой цифры.
            preg_match('/^(\D*)(.*)$/u', $part, $m);
            $out[] = ['label' => trim($m[1]) !== '' ? $m[1] : $label, 'value' => $m[2]];
        }

        return $out;
    }

    /**
     * Строка из одних чисел под строкой подписей: пары «подпись столбца — число». Подписей столько же — по порядку, меньше —
     * с правого края (у левого столбца подпись OCR теряет чаще). Не таблица — null.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private static function table(string $line, string $above): ?array
    {
        $values = preg_split('/\s{3,}|\t+/u', trim($line)) ?: [];
        $heads = $above === '' ? [] : (preg_split('/\s{3,}|\t+/u', trim($above)) ?: []);
        if (count($heads) < 2 || count($values) < 2 || count($heads) > count($values) || preg_grep('/\p{L}/u', $values)) {
            return null;
        }
        $shift = count($values) - count($heads);

        return array_map(fn ($v, $k) => [trim($heads[$k - $shift] ?? ''), $v], $values, array_keys($values));
    }

    /** Числа ячейки: цифры подряд, а 20 цифр — и группами через пробел («4070 2810 …»). @return list<string> */
    private static function numbers(string $value): array
    {
        $out = [];
        if (preg_match_all('/(?<![\d+])\d[\d ]{18,26}\d(?!\d)/', $value, $m)) {
            foreach ($m[0] as $run) {
                $d = str_replace(' ', '', $run);
                if (strlen($d) === 20) {
                    $out[] = $d;
                    $value = str_replace($run, ' ', $value);
                }
            }
        }
        preg_match_all('/(?<![\d.,\/-])\d{9,20}(?![\d.,\/]\d)/', $value, $m);

        return [...$out, ...$m[0]];
    }

    /** Число по виду и ключу; подпись решает только спорное (9 цифр — БИК или КПП) и откидывает чужое. */
    private static function classify(string $n, string $label, bool $branch, array &$nums): void
    {
        $len = strlen($n);
        $is = fn (string $word) => str_contains($label, $word);
        match (true) {
            ($len === 10 || $len === 12) && Checksum::inn($n) => $nums['inn'][$n] = true,
            ($len === 13 || $len === 15) && Checksum::ogrn($n) => $nums['ogrn'][$n] = true,
            $len === 9 && Checksum::bik($n) && ! $is('кпп') => $nums['bik'][$n] = true,
            $len === 9 && Checksum::kpp($n) && ! $branch => $nums['kpp'][$n] = true,
            $len === 20 && str_starts_with($n, '301') => $nums['corr'][$n] = true,
            $len === 20 && str_starts_with($n, '40') => $nums['account'][$n] = true,
            default => null,
        };
    }

    /** Подпись строчными, латинские и греческие двойники — кириллицей, без «ё». */
    public static function norm(string $s): string
    {
        return str_replace('ё', 'е', mb_strtolower(strtr($s, self::LOOKALIKE)));
    }

    /** Кириллическое слово с латинскими или греческими двойниками внутри — кириллицей («ПАΟ» → «ПАО»). */
    private static function cyr(string $s): string
    {
        return preg_replace_callback('/[\p{L}]+/u', fn ($m) => preg_match('/\p{Cyrillic}/u', $m[0]) ? strtr($m[0], self::LOOKALIKE) : $m[0], $s);
    }

    /**
     * Название: «Сокращённое наименование» первым, иначе строка с формой и кавычками («ООО «…»», «ИП Иванов…»), иначе полное
     * («Общество с ограниченной ответственностью «…»» → «ООО «…»»).
     *
     * @param  list<string>  $lines
     */
    private static function name(array $lines): ?string
    {
        $form = '(?:ООО|АО|ПАО|ЗАО|ОАО|НАО|ИП)';
        $fio = '([А-ЯЁа-яё-]+\s+[А-ЯЁа-яё-]+\s+[А-ЯЁа-яё-]+)';
        $found = null;
        foreach ($lines as $i => $line) {
            $line = self::unglue(self::cyr($line));
            // Банковские реквизиты пошли — названия дальше нет (01.12.2026, ИП Рогозинников: «В ФИЛИАЛ … АО "АЛЬФА-БАНК"» встал
            // названием, а ЕГРЮЛ показал его «в документе» под ФИО).
            if (preg_match('/обособлен/ui', $line) || preg_match('/^(банковские\s+реквизиты|р\/?\s*с(ч(ет)?)?\b|расч[её]тный\s+сч|бик\b)/ui', self::norm($line))) {
                break;
            }
            // «Индивидуальный предприниматель» своей строкой, ФИО — следующей.
            if ($found === null && preg_match('/^(индивидуальный\s+предприниматель|ип)\s*:?$/ui', trim($line))
                && preg_match('/^'.$fio.'$/u', self::split(trim(self::cyr($lines[$i + 1] ?? ''))), $m)) {
                $found = 'ИП '.mb_convert_case(mb_strtolower($m[1]), MB_CASE_TITLE);
            }
            $parts = preg_split('/\s{3,}/u', $line) ?: [$line];
            foreach ($parts as $k => $part) {
                // «Сокращенное наименование: ООО «…»» или ячейкой правее.
                if (preg_match('/^сокращ[^:]*:?\s*(.*)$/u', self::norm($part), $m)) {
                    $value = trim($m[1]) !== '' ? mb_substr($part, mb_strlen($part) - mb_strlen($m[1])) : ($parts[$k + 1] ?? '');
                    if (preg_match('/\p{L}{2}/u', $value)) {
                        return self::quotes(self::unglue($value));
                    }
                }
                // Банк и его филиал — не название организации.
                if (preg_match('/банк|филиал|^в\s/ui', $part)) {
                    continue;
                }
                if ($found === null && preg_match('/(?<![\p{L}])'.$form.'\s*[«"“][^»"”]*\p{L}.*$/u', $part, $m)) {
                    $found = self::quotes($m[0]);
                }
                if ($found === null && preg_match('/^(?:индивидуальный\s+предприниматель|ип)\s+([А-ЯЁа-яё-]+\s+[А-ЯЁа-яё-]+\s+[А-ЯЁа-яё-]+)/ui', self::unglue($part), $m)) {
                    $found = 'ИП '.mb_convert_case(mb_strtolower($m[1]), MB_CASE_TITLE);
                }
            }
        }

        return $found;
    }

    /** ФИО ИП со слипшимися словами OCR («ИП МирзаевМурад …» → «ИП Мирзаев Мурад …»); названия организаций («ТрансАвто») не трогаем. */
    private static function unglue(string $value): string
    {
        return preg_match('/^\s*(ип|индивидуальный\s+предприниматель)\s/ui', $value) ? self::split($value) : $value;
    }

    /** Слова, слипшиеся у OCR: «МурадИбрагимгаджиевич» → «Мурад Ибрагимгаджиевич». */
    private static function split(string $value): string
    {
        return preg_replace('/(\p{Ll})(\p{Lu})/u', '$1 $2', $value);
    }

    /** Кавычки — «ёлочками», недостающие закрывающие — в конец: «ООО«ТО«ПЕРСПЕКТИВА»» → «ООО «ТО «ПЕРСПЕКТИВА»»». */
    public static function quotes(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name), " \t,.;");
        $out = '';
        $open = 0;
        foreach (mb_str_split($name) as $i => $ch) {
            $prev = mb_substr($out, -1);
            if (in_array($ch, ['"', '«', '“', '„'], true) && ($ch !== '"' || $prev === '' || $prev === ' ' || $prev === '«' || $open === 0)) {
                if ($prev !== '' && $prev !== ' ' && $prev !== '«') {
                    $out .= ' ';
                }
                $out .= '«';
                $open++;

                continue;
            }
            if (in_array($ch, ['"', '»', '”'], true)) {
                if ($open > 0) {
                    $out .= '»';
                    $open--;
                }

                continue;
            }
            $out .= $ch;
        }

        return $out.str_repeat('»', $open);
    }

    /**
     * Юридический адрес: строка с индексом (6 цифр и запятая) после подписи адреса или первой такой, и продолжение строками ниже,
     * пока строка кончается запятой или следующая начинается с «д.», «корп.», «стр.», «пом.». Адрес подразделения — нет.
     *
     * @param  list<string>  $lines
     */
    private static function address(array $lines): ?string
    {
        // Подписанный адрес организации — и без индекса (30.11.2026, реквизиты текстом из WhatsApp: «Адрес: улица Мориса Тореза, д. 67,
        // …, г. Самара», а ниже «Адрес банка: 443009, …» — брался банковский). Адрес банка — не её.
        foreach ($lines as $line) {
            if (preg_match('/^\s*(?:юридический\s+|юр\.\s*)?адрес(?:\s+(?:регистрации|организации|местонахождения))?\s*[:\-–]\s*(.{10,})$/ui', $line, $m)
                && ! preg_match('/банк/ui', $line)
                && preg_match('/(^|[\s,])(г\.|город|ул\.|улица|обл|пр-кт|просп|пер\.|ш\.|наб\.|респ|край|р-н|пос|с\.|д\.|г\s|москва|санкт)/u', self::norm($m[1]))) {
                return trim(self::cyr(preg_replace('/\s+/u', ' ', $m[1])), ' ,.;');
            }
        }
        foreach ($lines as $i => $line) {
            if (preg_match('/обособлен|подразделени/ui', self::norm($line))) {
                return null;
            }
            // Адрес банка — не организации.
            if (preg_match('/адрес\s+банк|банк\w*\s*:\s*\d{6}/ui', $line)) {
                continue;
            }
            // После индекса — место: город, улица, область… (иначе это число из имени файла или даты).
            if (! preg_match('/(?<![\d.])(\d{6})(?!\d),?\s*(\p{L}.+)$/u', $line, $m)
                || ! preg_match('/(^|[\s,])(г\.|город|ул\.|улица|обл|пр-кт|просп|пер\.|ш\.|наб\.|респ|край|р-н|пос|с\.|д\.|г\s|москва|санкт)/u', self::norm($m[2]))) {
                continue;
            }
            $address = $m[1].', '.trim(preg_split('/\s{3,}/u', $m[2])[0]);
            for ($j = $i + 1; $j < count($lines) && $j <= $i + 3; $j++) {
                $next = trim(preg_split('/\s{3,}/u', $lines[$j])[0]);
                $cont = str_ends_with(rtrim($address), ',') || preg_match('/^(д\.|дом|№|корп|к\.\s*\d|стр|пом|кв|оф|комн|лит|эт)/ui', $next);
                if (! $cont || preg_match('/\d{9,}|инн|огрн|кпп|бик|счет|банк/ui', self::norm($next))) {
                    break;
                }
                $address .= ' '.$next;
            }

            // «№°6» — OCR дописал знак градуса к «№» (ИП Мирзаев, дом строкой ниже).
            return trim(self::cyr(preg_replace(['/№\s*°?\s*/u', '/\s+/u'], ['№ ', ' '], $address)), ' ,.;');
        }

        return null;
    }

    /**
     * Руководитель: ФИО после подписи «Генеральный директор», «Директор», «Руководитель» (той же строкой или ниже); слипшиеся
     * слова OCR («НиколайАлександрович») — разлепляются.
     *
     * @param  list<string>  $lines
     */
    private static function director(array $lines): ?string
    {
        $fio = '/([А-ЯЁ][а-яё]+(?:-[А-ЯЁ][а-яё]+)?)\s*([А-ЯЁ][а-яё]+)\s*([А-ЯЁ][а-яё]+(?:вич|вна|чна|оглы|кызы))/u';
        foreach ($lines as $i => $line) {
            $plain = self::norm($line);
            if (! preg_match('/директор|руководител|президент/u', $plain) || preg_match('/обособлен/u', $plain)) {
                continue;
            }
            $tail = self::cyr(preg_replace('/^.*?(?i:директор|руководитель|президент)[^\p{Lu}]*/u', '', $line));
            foreach ([$tail, self::cyr($lines[$i + 1] ?? '')] as $text) {
                if (preg_match($fio, $text, $m)) {
                    return "{$m[1]} {$m[2]} {$m[3]}";
                }
            }
        }

        return null;
    }

    /**
     * Банк: значение после подписи «Банк», «Наименование банка», «Банк получателя» (той же ячейкой или строкой ниже) и продолжение
     * в скобках строкой ниже («ФИЛИАЛ … БАНКА ВТБ» / «(ПАО) г. Москва»). Справочник БИК (`Banks`) потом даёт точное название.
     *
     * @param  list<string>  $lines
     */
    private static function bank(array $lines): ?string
    {
        foreach ($lines as $i => $line) {
            foreach (preg_split('/\s{3,}/u', $line) ?: [] as $k => $part) {
                $plain = self::norm($part);
                // «Банк» целым словом: «Банковские реквизиты» — не подпись (01.12.2026, было «овские реквизиты:»).
                if (! preg_match('/^(наименование\s+)?банк(а)?(?!\p{L})(\s+получателя)?\s*:?\s*/u', $plain, $m)) {
                    continue;
                }
                $value = trim(mb_substr($part, mb_strlen($m[0])));
                $value = $value !== '' ? $value : trim(preg_split('/\s{3,}/u', $line)[$k + 1] ?? '');
                if ($value === '' || preg_match('/^\d/', $value)) {
                    continue;
                }
                $next = trim($lines[$i + 1] ?? '');
                if (str_starts_with($next, '(')) {
                    $value .= ' '.$next;
                }

                return trim(self::cyr($value), ' ,.');
            }
        }

        return null;
    }
}

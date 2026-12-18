<?php

namespace App\Search;

use App\Cars\Names;
use App\Cars\Vin\Vin;
use App\Mail\Extraction\Code;
use App\Support\Phone;
use Illuminate\Support\HtmlString;

/**
 * Запрос поиска, разобранный один раз на всё, что из него можно вынуть (10.10.2026, владелец: «поиск должен быть прям
 * охуенным», «от кусков старого поиска везде избавиться»): номер убытка в любой записи и куском («647953»,
 * «647953-26»), VIN куском, госномер латиницей или кириллицей, телефон, номер предложения и счёта, слова. Одна дверь
 * для луп всех списков и для поиска в шапке трёх хостов: скоупы моделей (`Offer::search`, `Vehicle::search`,
 * `User::search`, `Invoice::search` …) принимают `string|Term`.
 *
 * Вставленный текст (18.12.2026, разбор журнала прода: вставляют карточку целиком «Toyota Camry, 2016⏎Москва, 77⏎Быстрое
 * одобрение…» и стирают по слову, пока не найдётся) — ищется первая строка: марка, модель, год; VIN и номер убытка — по
 * всему тексту. Номер и слово слитно («1127313sorento») — двумя словами.
 */
final class Term
{
    /** Слов в поиске не больше — дальше вставленное описание, а не запрос. */
    public const MAX_WORDS = 6;

    /** Запрос одной строкой; у вставленного текста из нескольких строк — первая. */
    public readonly string $raw;

    /** Номер убытка ключом (`Code::key`) — от четырёх цифр; сравнение подстрокой. */
    public readonly ?string $claim;

    /** Ключ номера без требования к цифрам — для сравнения `ref_key`/`claim_ref_key` куском; null у пустого. */
    public readonly ?string $key;

    /** Кусок VIN — латиница и цифры от пяти знаков (`Vin::normalize`). */
    public readonly ?string $vin;

    /** Кусок госномера без пробелов, латиницей. */
    public readonly ?string $plate;

    /** Телефон — цифры без кода страны (до десяти): полный номер или кусок от семи с признаками телефона. */
    public readonly ?string $phone;

    /** Только цифры (номер предложения, счёта, прежний номер). */
    public readonly ?string $digits;

    /** «счёт 12», «№ 12», голое число до шести цифр — номер счёта. */
    public readonly ?int $invoice;

    /** @var list<string> слова запроса, строчными; каждое должно найтись хоть в чём-то */
    public readonly array $words;

    /** @var list<string>|null что выделять в выдаче (`needles`) — считается один раз */
    private ?array $needles = null;

    public function __construct(string $raw)
    {
        // Строки — по любому переводу строки: с телефона вставленное приходит через U+2028.
        $lines = array_values(array_filter(
            array_map(fn ($line) => trim((string) preg_replace('/\s+/u', ' ', $line)), preg_split('/\v+/u', $raw) ?: []),
            self::meaningful(...),
        ));
        $text = implode(' ', $lines);
        $tokens = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $this->raw = $raw = $lines[0] ?? trim((string) preg_replace('/\s+/u', ' ', $raw));
        $compact = self::latin(mb_strtoupper((string) preg_replace('/\s+/u', '', $raw)));
        $onlyDigits = (string) preg_replace('/\D+/', '', $raw);

        // Номер убытка: запрос одним словом — он сам; в тексте из нескольких слов — слово вида номера («0385/046/07142/26
        // implementation Сегодня, 13:48»), иначе набранный запрос целиком («Z691 046 06472 26»); у вставленного текста без
        // такого слова — нет: ключ из всего текста — мусор.
        $pasted = count($lines) > 1 || count($tokens) > self::MAX_WORDS;
        $key = count($tokens) > 1 ? (self::codeIn($tokens) ?? ($pasted ? null : Code::key($raw))) : (self::meaningful($raw) ? Code::key($raw) : null);
        $this->key = $key !== '' ? $key : null;
        $this->claim = $this->key && preg_match_all('/\d/', $this->key) >= 4 ? $this->key : null;
        // VIN — своей картой (`Vin::normalize`: О→0, З→3), и только когда в запросе нет ничего, кроме букв и цифр: тогда
        // нормализация не выкидывает ни знака. Иначе — полный VIN словом где угодно в тексте («…, 2022, VIN LZGJX4W68NX043494»).
        $vin = Vin::normalize($raw);
        $chars = (string) preg_replace('/[\s\-]+/u', '', $raw);
        $this->vin = $vin && strlen($vin) >= 5 && strlen($vin) === mb_strlen($chars) && preg_match('/\d/', $vin) ? $vin : self::vinIn($text);
        $this->plate = mb_strlen($compact) >= 3 && preg_match('/\d/', $compact) && preg_match('/^[A-Z0-9]+$/', $compact) ? $compact : null;
        // Телефон — полный номер (10–11 цифр) или кусок от семи с признаками телефона («+7», скобки, цифры через пробел):
        // номер убытка и номер предложения телефоном не считаются, иначе тянули бы машины с похожим телефоном владельца.
        $phoneLike = strlen($onlyDigits) >= 10 || (strlen($onlyDigits) >= 7 && preg_match('/[+()]|\d\s+\d/', $raw));
        $this->phone = $phoneLike && strlen($onlyDigits) <= 11 && preg_match('/^[\d\s()+\-]+$/', $raw)
            ? substr(Phone::normalize($onlyDigits) ?? $onlyDigits, -10) : null;
        $this->digits = $onlyDigits !== '' && preg_match('/^[\d\s№#]+$/u', $raw) ? $onlyDigits : null;
        $this->invoice = preg_match('/^(?:сч[её]т|№|#)\s*№?\s*(\d{1,6})$/ui', $raw, $m) ? (int) $m[1]
            : ($this->digits !== null && strlen($this->digits) <= 6 ? (int) $this->digits : null);
        $this->words = self::wordsOf($raw);
    }

    /**
     * Слова запроса: знаки по краям слова отрезаются («дизель;» — «дизель», дефис внутри остаётся — «cr-v»), повторы
     * выкидываются. Вставили целое описание машины (19.10.2026, «Great Wall Poer King Kong 2023 Самара 63
     * автоматическая; дизель; 2,0 л …» — 29 слов, каждое своим `exists` через И, 1,5 с на прогоне) — однобуквенные и
     * одноцифровые слова уходят, ищутся первые `MAX_WORDS`: это марка, модель и год. Номер и слово слитно («1127313sorento»,
     * «camry2016»: число от четырёх цифр и слово от трёх букв) — двумя словами; слово, набранное дважды подряд («x6x6»,
     * «polpol»: поле не очистили), — одним.
     *
     * @return list<string>
     */
    private static function wordsOf(string $raw): array
    {
        $words = [];
        foreach (preg_split('/[\s,;:!?()\[\]{}«»"\'“”„…]+/u', mb_strtolower($raw)) ?: [] as $word) {
            $word = (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word);
            // Половина с буквой и цифрой или от трёх букв: «2020», «0505» и «tata» — не повтор.
            $half = mb_substr($word, 0, intdiv(mb_strlen($word), 2));
            if ($word === $half.$half && preg_match('/\p{L}/u', $half) && (preg_match('/\d/', $half) || mb_strlen($half) >= 3)) {
                $word = $half;
            }
            // Кусок VIN («wkesd000000726888», «xta2191400») не делится: буквы и цифры VIN — одно слово.
            $parts = ! preg_match('/^[a-hj-npr-z0-9]{10,}$/', $word) && preg_match('/^(?:(\d{4,})(\p{L}{3,})|(\p{L}{3,})(\d{4,}))$/u', $word, $m)
                ? array_filter(array_slice($m, 1), fn ($p) => $p !== '') : [$word];
            foreach ($parts as $part) {
                if ($part !== '') {
                    $words[$part] = $part;
                }
            }
        }
        if (count($words) > self::MAX_WORDS) {
            // Одни буквы — ищутся они же: пустой список слов нашёл бы всё.
            $words = array_slice(array_filter($words, fn ($w) => mb_strlen($w) > 1) ?: $words, 0, self::MAX_WORDS);
        }

        return array_values($words);
    }

    public static function of(string|self $raw): self
    {
        return $raw instanceof self ? $raw : new self($raw);
    }

    /**
     * Запрос без слов, которых нет нигде (18.12.2026: «BMW 5 серии, 2019» пусто из-за лишнего слова, вставленную карточку
     * стирали по слову): `$found` — слово само по себе что-то находит; что после года за маркой или моделью — город, регион,
     * цена — уходит тоже. Второй проход поиска в шапке, когда по всем словам пусто. null — убирать нечего или не останется
     * ни одного слова длиннее буквы, кроме года.
     *
     * @param  callable(string): bool  $found
     */
    public function relaxed(callable $found): ?self
    {
        if (count($this->words) < 2) {
            return null;
        }
        $keep = [];
        $named = false;
        foreach ($this->words as $word) {
            if (preg_match('/^(?:19|20)\d\d$/', $word)) {
                $keep[] = $word;
                if ($named) {
                    break;
                }
            } elseif ($found($word)) {
                $keep[] = $word;
                // Одна буква или цифра находится всегда — запрос из неё одной ничего не ищет.
                $named = $named || mb_strlen($word) > 1;
            }
        }

        return $named && $keep !== $this->words ? new self(implode(' ', $keep)) : null;
    }

    /**
     * Запрос в другой раскладке клавиатуры (18.12.2026: «еутуе» — tenet, «фгвш й» — audi q, «рщц» — how): проход поиска в
     * шапке, когда пусто. Только если в другой раскладке каждое слово — начало имени марки или модели (`Names::carWord`):
     * иначе на любую опечатку уходил бы лишний проход. null — раскладка ничего не даёт.
     */
    public function swapped(): ?self
    {
        $other = self::layout($this->raw);
        if ($other === null) {
            return null;
        }
        $t = new self($other);
        $named = array_values(array_filter($t->words, fn ($w) => preg_match('/\p{L}/u', $w)));

        // Букв от трёх («лф» — и «ka», и что угодно), каждое слово с буквами — начало имени марки или модели («kfn» — «лат»
        // в середине «Атланта» — не в счёт), и в нём не меньше одной буквы («Х6» — это «{6», а не марка).
        return mb_strlen(implode('', $named)) >= 3 && array_all($named, fn ($w) => Names::carWord($w, start: true)) ? $t : null;
    }

    /** Текст, набранный не в той раскладке, — в другой: кириллица в латиницу или наоборот; смесь — null. */
    private static function layout(string $text): ?string
    {
        $ru = mb_str_split('йцукенгшщзхъфывапролджэячсмитьбюёЙЦУКЕНГШЩЗХЪФЫВАПРОЛДЖЭЯЧСМИТЬБЮЁ');
        $en = mb_str_split('qwertyuiop[]asdfghjkl;\'zxcvbnm,.`QWERTYUIOP{}ASDFGHJKL:"ZXCVBNM<>~');
        $cyrillic = (bool) preg_match('/\p{Cyrillic}/u', $text);
        if ($cyrillic === (bool) preg_match('/[a-z]/i', $text)) {
            return null;
        }
        $other = strtr($text, $cyrillic ? array_combine($ru, $en) : array_combine($en, $ru));

        return $other !== $text ? $other : null;
    }

    /** Слово вида номера убытка в тексте: части через «/» или «-», от шести цифр («0385/046/07142/26», «898649/2026»). */
    private static function codeIn(array $tokens): ?string
    {
        foreach ($tokens as $token) {
            $token = (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $token);
            if (preg_match('/^[\p{L}\p{N}]+(?:[\/\\\\-][\p{L}\p{N}]+)+$/u', $token) && preg_match_all('/\d/', $token) >= 6) {
                return Code::key($token);
            }
        }

        return null;
    }

    /** Полный VIN словом в тексте — семнадцать знаков, есть цифра и буква. */
    private static function vinIn(string $text): ?string
    {
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) === 17 && ($vin = Vin::full($word)) && preg_match('/\d/', $vin) && preg_match('/[A-Z]/', $vin)) {
                return $vin;
            }
        }

        return null;
    }

    /** Нечего искать: пусто или ни буквы, ни цифры («№», «-») — иначе `like '%%'` нашёл бы всё. */
    public function blank(): bool
    {
        return ! self::meaningful($this->raw);
    }

    /**
     * То же правило для списка в памяти (долги парковки считаются, а не выбираются): каждое слово запроса — кусок хоть
     * одного из значений; пустой запрос подходит всему.
     */
    public function matches(?string ...$values): bool
    {
        $haystack = mb_strtolower(implode(' ', array_filter($values)));

        return array_all($this->words, fn ($w) => str_contains($haystack, $w));
    }

    /** Строка для `like` подстрокой: `%` и `_` из запроса — буквально. */
    public static function like(string $value, bool $prefix = false): string
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);

        return ($prefix ? '' : '%').$escaped.'%';
    }

    /** `like` по запросу целиком, строчными. */
    public function contains(): string
    {
        return self::like(mb_strtolower($this->raw));
    }

    /**
     * Строка выдачи с совпадением, выделенным `<mark>`: запрос целиком и каждое слово сравниваются по буквам и цифрам
     * (разделители, регистр и кириллица того же начертания не мешают: «647953-26» горит в «647953/2026» целиком —
     * по ключу номера, «а123вс» — в «А 123 ВС»). Текст экранируется здесь же.
     */
    public function mark(?string $text): HtmlString
    {
        $chars = mb_str_split((string) $text);
        $hay = '';
        $at = [];
        foreach ($chars as $i => $c) {
            if (preg_match('/[\p{L}\p{N}]/u', $c)) {
                // Свёртка бывает длиннее буквы («ß» → «ss»): каждая её буква помнит исходную позицию, иначе подсветка
                // съезжала, а индекс выходил за край.
                foreach (mb_str_split(self::fold($c)) as $folded) {
                    $hay .= $folded;
                    $at[] = $i;
                }
            }
        }
        $lit = [];
        foreach ($this->needles() as $needle) {
            $len = mb_strlen($needle);
            for ($from = 0; ($p = mb_strpos($hay, $needle, $from)) !== false; $from = $p + $len) {
                for ($k = $at[$p]; $k <= $at[$p + $len - 1]; $k++) {
                    $lit[$k] = true;
                }
            }
        }
        $html = '';
        $open = false;
        foreach ($chars as $i => $c) {
            if (isset($lit[$i]) !== $open) {
                $html .= ($open = ! $open) ? '<mark class="search-mark">' : '</mark>';
            }
            $html .= e($c);
        }

        return new HtmlString($html.($open ? '</mark>' : ''));
    }

    /**
     * @return list<string> что выделять: запрос целиком, слова и их написания по справочнику («хендай» — горит «Hyundai»,
     *                      `Names::spellings`), свёрнутые как `mark` сворачивает текст
     */
    private function needles(): array
    {
        if ($this->needles !== null) {
            return $this->needles;
        }
        $spelled = [];
        foreach ($this->words as $word) {
            if (preg_match('/\p{L}/u', $word)) {
                $spelled = [...$spelled, ...array_merge(...array_values(Names::spellings($word)))];
            }
        }
        $parts = array_unique([$this->raw, (string) $this->key, ...(count($this->words) > 1 ? $this->words : []), ...$spelled]);
        $folded = array_map(fn ($p) => implode('', array_map(self::fold(...), mb_str_split((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $p)))), $parts);

        return $this->needles = array_values(array_filter($folded, fn ($n) => mb_strlen($n) >= 2));
    }

    private static function fold(string $char): string
    {
        return mb_strtolower(self::latin(mb_strtoupper($char)));
    }

    /** Кириллица того же начертания — латиницей (`Code::HOMOGLYPHS`). */
    public static function latin(string $upper): string
    {
        return strtr($upper, Code::HOMOGLYPHS);
    }

    /** SQL: столбец, где кириллица того же начертания переведена в латиницу (госномер). */
    public static function latinSql(string $column): string
    {
        return "translate({$column}, '".implode('', array_keys(Code::HOMOGLYPHS))."', '".implode('', Code::HOMOGLYPHS)."')";
    }

    /** SQL: только цифры столбца (телефоны пишут как попало). */
    public static function digitsSql(string $column): string
    {
        return "regexp_replace(coalesce({$column}, ''), '\\D', '', 'g')";
    }

    private static function meaningful(string $value): bool
    {
        return (bool) preg_match('/[\p{L}\p{N}]/u', $value);
    }
}

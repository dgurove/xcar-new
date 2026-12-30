<?php

namespace App\Mail\Extraction\Templates;

use App\Cars\Category;
use App\Cars\Names;
use App\Cars\Region;
use App\Cars\Settlement;
use App\Mail\Extraction\CodeMatcher;
use App\Mail\Extraction\ParkExtractor;
use App\Mail\Extraction\Patterns;
use App\Mail\Extraction\QuotationStripper;
use App\Offers\Pricing;
use App\Support\Phone;
use Carbon\Carbon;

/**
 * Шаблон страховой: как из темы и тела достать машину. Поле — значение с
 * источником (subject/body), чтобы модератор видел, откуда что взялось.
 */
abstract class Template
{
    // Год не из номера убытка («677209-2026», «0790/046/00728/25»).
    protected const YEAR = '/(?<![\d\-\/])\b(?:'.Patterns::YEAR.')\b(?![\d\-\/])/u';

    /** Цена ТС из письма не бывает дороже — дальше опечатка. */
    public const MAX_PRICE = 100_000_000;

    protected const STOP_WORDS = ['ТС', 'авто', 'автомашина', 'транспортное средство'];

    public function __construct(protected CodeMatcher $matcher = new CodeMatcher) {}

    abstract public function extract(string $subject, string $body): array;

    /**
     * Что письма всех вендоров говорят одинаково: срок ответа, страхователь с
     * телефоном, признаки ТС, НДС, держатель, требования к документам,
     * «находится в …». Одно место на все шаблоны и стоянку; поля, которые
     * шаблон уже нашёл, не перекрываются.
     */
    public static function common(string $subject, string $text, ?\DateTimeInterface $on = null): array
    {
        $plain = trim((string) preg_replace('/[ \t]+/u', ' ', (string) preg_replace('/[*_]+/u', '', $text)));
        $joined = (string) preg_replace('/\s+/u', ' ', $plain);
        $fields = [];
        $put = function (string $field, mixed $value) use (&$fields) {
            if ($value !== null && $value !== '' && $value !== []) {
                $fields[$field] = ['value' => $value, 'source' => 'body'];
            }
        };

        $put('answer_by', self::answerBy($joined, $on));
        [$name, $phone] = self::insured(ParkExtractor::beforeSignature($plain));
        // Все контакты владельца из своих слов письма (17.11.2026, Т-Страхование: «просьба связаться… Нужина Елена
        // Александровна +7(906)… / Нужин Владислав Николаевич +7(967)…» — без слова-якоря, двое): строки «ФИО телефон».
        $contacts = self::contacts($plain);
        $put('contacts', $contacts);
        if ($name === null && $phone === null && $contacts) {
            [$name, $phone] = [$contacts[0]['name'], $contacts[0]['phone']];
        }
        $put('insured_name', $name);
        $put('insured_phone', $phone);
        $put('flags', self::flags($joined));
        if (preg_match('/НДС\s+не\s+облага/iu', $joined)) {
            $fields['vat'] = ['value' => false, 'source' => 'body'];
        } elseif (preg_match('/\bс\s+НДС\b/iu', $joined)) {
            $fields['vat'] = ['value' => true, 'source' => 'body'];
        }
        $put('holder', self::holder($joined));
        // Ответственный по убытку — кто написал у вендора; у пересланного письма он в заголовке «От:».
        // Наше же письмо в цитате («From: XCAR <deal@xcar.ru>») — не ответственный вендора.
        if (preg_match('/^\s*(?:>\s*)*(?:От|From):\s*([^<\n]{2,80}?)\s*<([^>\n]+)>/mu', (string) $text, $m) && ! self::ours($m[1], $m[2])) {
            $put('contact_name', trim($m[1], " \t\"'"));
        }
        $put('docs_required', self::docsRequired($joined));
        // «На месте, где находится машина, Вы подписываете…» (Совкомбанк, 07.11.2026) — оборот, а не место.
        // «Регион, где сейчас стоит ТС» нашего же запроса — тоже не место (18.11.2026: адресом осмотра двух черновиков стало «ТС»).
        if (preg_match('/(?<!где\s)(?<!где\sсейчас\s)\b(?:находится|находятся|стоит)\s+(?:в|на)?\s*([^\n;]{3,80})/iu', $plain, $m)
            && mb_strlen($where = rtrim(trim($m[1]), ' ,.')) >= 4 && ! preg_match('/^(?:ТС|авто\w*|машина)\b/iu', $where)
            // «Акт находится во вложении к данному письму» (Совкомбанк, 01.12.2026: адресом вывоза стало «о вложении к данному письму»).
            && ! preg_match('/письм|вложени|приложени|файл/iu', $where)) {
            $put('location', $where);
        }
        // «Марка X Модель Y» — только марка из словаря: «Марка не указана Модель …» маркой не станет и в справочник не попадёт.
        if (preg_match('/\bМарка\s+([A-Za-zА-Яа-яЁё-]{2,})\s+Модель\s+([^\n]{1,30})/u', $plain, $m) && ($found = Names::find(trim($m[1]).' '.trim($m[2])))) {
            $put('brand', $found['brand']->name);
            $put('model', $found['model'] ?: trim($m[2]));
        }
        if (preg_match('/\b(?:вывоз|вывезти|забрать|связаться\s+с\s+клиентом|передач[аеи]\s+(?:ТС|ГОТС))/iu', $subject.' '.$joined)) {
            $fields['request'] = ['value' => 'tow', 'source' => 'body'];
        }
        if ($category = Category::guess($subject.' '.$joined)) {
            $fields['category'] = ['value' => $category->value, 'source' => 'body'];
        }

        return $fields;
    }

    /** «СРОК ТОРГОВ: до 17.08.26 до 16:00», «Ответ просьба дать к 01.09 до 12:00», «торги до 04.08.2026 г., 16.00», «сообщить до 03.09.18.00». */
    private static function answerBy(string $text, ?\DateTimeInterface $on): ?string
    {
        $text = (string) preg_replace_callback('/\b(\d{1,2}\.\d{2})\.([01]\d|2[0-3])\.([0-5]\d)\b(?!\.\d)/u', fn ($m) => $m[1].' '.$m[2].':'.$m[3], $text);   // «03.09.18.00» — дата и время через точку
        $anchor = '(?:срок\s+торгов|торги|ответ|решени\w*|сообщить|предложени\w*\s+(?:принимаются|ждём|ждем))';
        $date = '(\d{1,2})\.(\d{2})(?:\.(\d{2,4}))?';
        // Время — «до 16:00», «16.00» или словами: «до 08.10 – 18 часов» (Т-Страхование, 14.10.2026).
        $time = '(?:\s*(?:г\.?|года)?\s*[,;]?\s*(?:до|в|к)?\s*(?:(\d{1,2})[:.](\d{2})|[–—-]?\s*(\d{1,2})\s*(?:час|ч(?![а-яё]))))?';
        if (! preg_match('/'.$anchor.'[^\d\n]{0,40}?(?:до|к)\s*'.$date.$time.'/iu', $text, $m)) {
            return null;
        }
        $base = $on ? Carbon::instance(\DateTime::createFromInterface($on)) : now();
        $year = isset($m[3]) && $m[3] !== '' ? (int) (strlen($m[3]) === 2 ? '20'.$m[3] : $m[3]) : (int) $base->format('Y');
        try {
            [$hour, $minute] = match (true) {
                ($m[4] ?? '') !== '' => [(int) $m[4], (int) $m[5]],
                ($m[6] ?? '') !== '' => [(int) $m[6], 0],
                default => [23, 59],
            };
            $at = Carbon::create($year, (int) $m[2], (int) $m[1], $hour, $minute, 0, 'Europe/Moscow');
        } catch (\Throwable) {
            return null;
        }
        if (! isset($m[3]) || $m[3] === '') {
            if ($at->lt($base->copy()->subDays(30))) {
                $at->addYear();
            }
        }

        return $at->toIso8601String();
    }

    /**
     * Страхователь: строка с телефоном сразу после слов про клиента («Просьба связаться с клиентом…»).
     * По 150 письмам Альфы имя стоит в той же строке, до или после номера: «8-985-171-19-90 Александр»,
     * «Михаил 8-916-987-12-37», «8-903-660-97-52 - Игорь», «Юр. л. Представитель Евгений 8-915-…»,
     * «Контактное лицо … - Хитров Игорь Игоревич, тел. +79036722323», «8-900-… Анастасия/ 8-950-… Александр».
     * Подпись сотрудника страховой («Чеченев Руслан / тел. 89653313811») стоит после «С уважением» и не берётся.
     */
    private static function insured(string $text): array
    {
        $phone = Patterns::PHONE;
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: [])));
        $line = null;
        foreach ($lines as $i => $l) {
            if (! preg_match('/клиент|страховател|собственник|владел|представител|контакт/iu', $l)) {
                continue;
            }
            // Телефон в этой же строке, строкой выше («8-985-… Анастасия» перед «Как только клиент сдаст ТС») или в трёх следующих; подпись — стоп.
            foreach (array_slice($lines, max(0, $i - 1), 5) as $cand) {
                if (preg_match('/^(с\s+уважением|уважением|best regards)/iu', $cand)) {
                    break;
                }
                // Телефон стоянки поставщика — не страхователь (11.11.2026, Альфа «ДКП подготовлен»: «контакты для связи …»
                // строкой выше, «Телефон стоянки: +7(495)6691111» — встал телефоном страхователя и галкой шага).
                if (preg_match('/тел\w*\.?\s+стоянк/iu', $cand)) {
                    continue;
                }
                if (preg_match('/'.$phone.'/u', $cand)) {
                    $line = $cand;
                    break 2;
                }
            }
        }
        if ($line === null) {
            return [null, null];
        }
        preg_match('/'.$phone.'/u', $line, $pm, PREG_OFFSET_CAPTURE);
        $raw = $pm[0][0];
        // Имя у номера — одна дверь со списком контактов (`nameAround`): «Анастасия/ 8-950-… Александр» даёт Анастасию.
        $name = self::nameAround($line, $pm[0][1], $raw);
        $normalized = Phone::normalize($raw);

        return [$name ? trim($name) : null, $normalized ? Phone::format($normalized) : trim($raw)];
    }

    /** Наш адрес или имя («XCAR», `…@xcar.ru`). */
    private static function ours(string $name, string $email): bool
    {
        return (bool) preg_match('/xcar/iu', $name.' '.$email);
    }

    /**
     * Контакты владельца — свои слова письма до подписи и до цитаты: строка с телефоном и ФИО рядом («Нужина Елена
     * Александровна +7(906)041-41-67», «8-985-171-19-90 Александр») или ФИО строкой выше голого номера. 8-800 и номера после
     * «С уважением» (подпись сотрудника страховой: «Тел.: +7 (495) 648-10-00, Доб. 8787»), офисные («доб.», «факс») и без имени
     * не берутся; один номер — один раз.
     *
     * @return list<array{name: ?string, phone: string}>
     */
    public static function contacts(string $text): array
    {
        $out = [];
        $prev = null;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            // Подпись или цитата — дальше не свои слова: «С уважением», «--», «От:» / «From:», заголовок цитаты Gmail и почты
            // («пн, 17 нояб. 2026 г. в 11:46, Павел <p@x.ru>:», «… пишет:», «… wrote:»), строка из одного «Спасибо».
            if (preg_match('/^(?:>|с\s+уважением|c\s+уважением|уважением|best regards|--\s*$|-{3,}|(?:От|From|Sent|Отправлено|Исходное письмо)\b)/iu', $line)
                || preg_match('/(?:<[^<>\s]+@[^<>\s]+>\s*:|\b(?:пишет|написал\w*|wrote)\s*:)\s*$/iu', $line)
                || preg_match('/^(?:спасибо|благодарю|благодарим)[!.,]*$/iu', $line)) {
                break;
            }
            if ($line === '') {
                continue;
            }
            if (! preg_match_all('/'.Patterns::PHONE.'/u', $line, $all, PREG_OFFSET_CAPTURE)) {
                $prev = preg_match('/^(?:[А-ЯЁ][а-яё]+(?:-[А-ЯЁ][а-яё]+)?\s+){1,2}[А-ЯЁ][а-яё]+$/u', $line) ? $line : null;

                continue;
            }
            foreach ($all[0] as [$raw, $offset]) {
                $normalized = Phone::normalize($raw);
                // Офисный номер («…, доб. 8787», «факс») — сотрудник, а не владелец; «Тел.: …» подписи без имени отсеет имя ниже.
                $label = preg_match('/факс\w*\.?\s*:?\s*$/iu', substr($line, 0, $offset)) || preg_match('/^\s*,?\s*доб/iu', substr($line, $offset + strlen($raw)));
                if (! $normalized || str_starts_with($normalized, '7800') || $label || isset($out[$normalized])) {
                    continue;
                }
                // Только с именем: голый номер без человека — не контакт владельца (подпись, телефон стоянки).
                if ($name = self::nameAround($line, $offset, $raw) ?? $prev) {
                    $out[$normalized] = ['name' => $name, 'phone' => Phone::format($normalized)];
                }
            }
            $prev = null;
        }

        return array_values($out);
    }

    /** Имя у номера в строке: после него — первые слова с заглавной, до него — последние; не больше трёх. */
    private static function nameAround(string $line, int $offset, string $raw): ?string
    {
        $phone = Patterns::PHONE;
        $before = preg_split('/'.$phone.'/u', substr($line, 0, $offset));
        $before = (string) end($before);
        $after = preg_split('/'.$phone.'/u', substr($line, $offset + strlen($raw)))[0] ?? '';
        $noise = '/\b(Юр|л|Л|Представитель(?:ница)?|представител[ья]|собственника?|Контактн\w*|лицо|со|стороны|тел|Тел|Телефон|Контакт|по|доверенности|или|ПАО|ООО|АО|ИП|от|Со|Клиент\w*|Страховател\w*|Владел\w*|Просьба|Просим|Прошу|Связаться|Номер|Моб\w*|Сот\w*|Добрый|День|Здравствуйте|Уважаем\w*|Коллеги|Доб\w*)\b\.?/iu';
        $word = '[А-ЯЁ][а-яё]{2,}(?:-[А-ЯЁ][а-яё]{2,})?';
        $clean = fn (string $s) => preg_replace('/[\s"«»,;:\-–—\/()]+/u', ' ', (string) preg_replace($noise, ' ', $s));
        if (preg_match('/^\s*((?:'.$word.'\s+){0,2}'.$word.')/u', $clean($after), $m)) {
            return trim($m[1]);
        }
        if (preg_match('/((?:'.$word.'\s+){0,2}'.$word.')\s*$/u', $clean($before), $m)) {
            return trim($m[1]);
        }

        return null;
    }

    /** @return list<string> */
    private static function flags(string $text): array
    {
        $flags = [];
        $has = fn (string $re) => (bool) preg_match($re, $text);
        if ($has('/ТС\s+кредитн/iu') && ! $has('/не\s+кредитн/iu')) {
            $flags[] = 'credit';
        }
        if ($has('/лизинг/iu')) {
            $flags[] = 'leasing';
        }
        if ($has('/в\s+залоге|залог\w*\s+у\b/iu')) {
            $flags[] = 'pledged';
        }
        if ($has('/принадлежит\s+юр/iu')) {
            $flags[] = 'legal_owner';
        }
        if ($has('/ограничени/iu') && ! $has('/ограничений\s+(?:ГИБДД\s+)?нет/iu')) {
            $flags[] = 'restricted';
        }
        if ($has('/жд[уё]м?\s+[^.]{0,40}?(?:ключи|СТС)/iu')) {
            $flags[] = 'keys_pending';
        }

        return $flags;
    }

    /** «(ОТП Банк)», ««Совкомбанк Лизинг»», «лизинговая СКБЛ». */
    private static function holder(string $text): ?string
    {
        foreach (['/«(?![^»]*страхов)([^»]{3,40}?(?:лизинг|банк)[^»]{0,20})»/iu', '/\(([^()«»]{2,30}?(?:банк|лизинг)[^()«»]{0,12})\)/iu', '/лизингов\w*\s+([А-ЯЁ]{3,8})\b/u'] as $re) {
            if (preg_match($re, $text, $m)) {
                return trim($m[1]);
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function docsRequired(string $text): array
    {
        $docs = [];
        $has = fn (string $re) => (bool) preg_match($re, $text);
        if ($has('/акт\w*\s+(?:п\/п|при[её]м)/iu') || $has('/дв[ае]\s+акт/iu')) {
            $docs[] = 'handover_act';
        }
        if ($has('/акт\w*\s+хранени/iu')) {
            $docs[] = 'storage_act';
        }
        if ($has('/соглашени/iu')) {
            $docs[] = 'agreement';
        }
        if ($has('/дв[ае]\s+(?:акт|соглашени)/iu')) {
            $docs[] = 'two_copies';
        }
        if ($has('/цветн\w*\s+скан/iu')) {
            $docs[] = 'color_scan';
        }
        if ($has('/скан\w*[\s\\\\\/]*(?:фото\s+)?подписан/iu')) {
            $docs[] = 'signed_scan';
        }
        if ($has('/фото(?:графи[июя])?\s+(?:ТС|автомобил|машин)/iu')) {
            $docs[] = 'photos';
        }

        return $docs;
    }

    protected function subjectOf(?string $subject, ?string $body): string
    {
        return Patterns::cleanSubject(QuotationStripper::forwardedSubject($body) ?? $subject);
    }

    protected function firstCode(string $text): ?string
    {
        return $this->matcher->findAll($text)[0] ?? null;
    }

    protected function match(string $pattern, string $text): ?string
    {
        return $text !== '' && preg_match($pattern, mb_strtoupper($text), $m) ? $m[0] : null;
    }

    /** VIN из текста письма — общая форма и заглушки (`Patterns::vin`). */
    protected function vin(string $text): ?string
    {
        return Patterns::vin($text);
    }

    protected function put(array &$fields, string $field, mixed $value, string $source): void
    {
        if ($value !== null && $value !== '' && ! isset($fields[$field])) {
            $fields[$field] = ['value' => $value, 'source' => $source];
        }
    }

    /**
     * Текст тела для правил: без разметки письма («*Цена за* *ЛОТ*» — звёздочки между словами рвали `\s+`), неразрывные
     * и тонкие пробелы — обычными, пробелы и табы схлопнуты; переводы строк остаются.
     */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace('/^(?:[ \t]*>)+[ \t]?/mu', '', $text);   // знаки цитаты в начале строк
        $text = (string) preg_replace('/[*_]+/u', '', $text);
        $text = (string) preg_replace('/[\x{00A0}\x{2007}\x{202F}\t ]+/u', ' ', $text);

        return trim((string) preg_replace('/ *\n */u', "\n", $text));
    }

    /** Сумма «685 713», «933333», «5 211 000,00»: разряды через пробел или слитно, копейки отрезаются. */
    public const MONEY = '(\d{1,3}(?: \d{3})+|\d{4,9})(?:[,.]\d{1,2}(?!\d))?';

    /**
     * Цена в записке сотрудника над пересылкой (18.11.2026, BMW X5 Росгосстраха: «База стоимость 6375000₽» Андрея — закупочная,
     * а «Стоимость авто 13 000 000» в письме страховой — страховая стоимость): «база», «закупочная», «цена», «стоимость» и сумма.
     */
    public static function notedPrice(?string $note): ?int
    {
        return $note && preg_match('/(?:баз\w*|закуп\w*|цен\w*|стоимост\w*)\D{0,25}?'.self::MONEY.'/ui', self::joined($note), $m) ? self::money($m[1]) : null;
    }

    public static function money(string $digits): ?int
    {
        $value = (int) preg_replace('/\D/u', '', $digits);

        return $value >= Pricing::MIN && $value <= self::MAX_PRICE ? $value : null;
    }

    /** Перенос строки посреди фразы — пробел; абзацы — пустой строкой — остаются. */
    private static function joined(string $text): string
    {
        return (string) preg_replace('/(?<!\n)\n(?!\n)/u', ' ', self::plain($text));
    }

    /**
     * Цена лота одной подписью (14.10.2026, Т-Страхование пишет по-разному): «Цена за Лот* по победному ОП 779 000, предлагаем
     * забрать за 750 000» — 779 000; «Сумма за лот 685 713 руб.»; «Стоимость лота 933333»; «Цена за ЛОТ 5 211 000,00р.». Подпись
     * сама говорит, что это цена, — валюта после неё необязательна. Отличается от закупочной заведённой машины — переоценка
     * (`Offers\Actions\DetectReprice`, 15.11.2026).
     */
    public static function lotPrice(string $text): ?int
    {
        return preg_match('/(?:цена|сумма|стоимость)\s+(?:за\s+)?(?:лот|оффер)\w*\D{0,40}?'.self::MONEY.'/ui', self::joined($text), $m) ? self::money($m[1]) : null;
    }

    protected function price(string $text): ?int
    {
        // Перенос строки посреди фразы — пробел (13.11.2026, ИНСАЙТ, пересылка с почты Mail: «максимальное предложение у нас
        // 805\n000 руб.» — разряды разорвал перенос, и закупочная не встала); абзацы — пустой строкой — остаются.
        $text = self::joined($text);
        if ($text === '') {
            return null;
        }
        if ($lot = self::lotPrice($text)) {
            return $lot;
        }
        $money = self::MONEY;
        foreach ([
            '/оценены\D{0,20}?'.$money.'\D{0,6}(?:руб|р\.)/ui',
            '/Максимальное\s+предложение\D{0,20}?'.$money.'\D{0,6}(?:руб|р\.)/ui',
            // Интери: «Стоимость тс по аукциону 238 000,00. Интересна тс?» — без «руб.» (30.12.2026, владелец: «ставь цену»).
            '/стоимост\w*\s+(?:(?:тс|авто\w*)\s+)?по\s+аукциону\s*[:–—-]?\s*'.$money.'/ui',
        ] as $pattern) {
            // «оценены 477 000 100 руб.» Совкомбанка — опечатка; сумму дороже сотни миллионов не берём (`money`).
            if (preg_match($pattern, $text, $m) && ($value = self::money($m[1]))) {
                return $value;
            }
        }

        return null;
    }

    /**
     * «Цена 678000,00», «цена 678 000,00», «Новая цена 430 000» — без «руб.» и слова «лот» (22.12.2026, Абсолют: три машины
     * стояли без закупочной). Первая в письме — свежая: под ней бывает прежняя переписка. Запасная: берётся, когда другой цены нет.
     */
    public static function barePrice(string $text): ?int
    {
        return preg_match('/(?<![\p{L}\d])цена\s*[:–—-]?\s*'.self::MONEY.'(?!\s*(?:км|%|\d))/ui', self::joined($text), $m) ? self::money($m[1]) : null;
    }

    /**
     * Переоценка в ответе страховой по уже заведённой машине (28.10.2026, Совкомбанк: «Новая стоимость – 433 200 руб.»,
     * «будем переоценивать … Новая цена будет к концу недели» — без суммы не берётся): «новая стоимость / цена», «переоценили
     * … N», «стоимость составит / составляет N», «снизили / изменили стоимость до N»; «на N» — разница, не цена. `Offers\Actions\DetectReprice`.
     */
    public static function newPrice(string $text): ?int
    {
        $text = self::plain($text);
        $money = self::MONEY;
        foreach ([
            '/нов\w*\s+(?:стоимост\w*|цен\w*)\D{0,25}?'.$money.'/ui',
            '/переоцен\w*\D{0,40}?'.$money.'\D{0,6}(?:руб|р\.|₽)/ui',
            '/стоимост\w*\s+(?:составит|составляет|теперь|снижен\w*\s+до)\D{0,15}?'.$money.'/ui',
            '/(?:снизил\w*|изменил\w*)\s+(?:стоимост\w*|цен\w*)\s+до\D{0,10}?'.$money.'/ui',
        ] as $pattern) {
            if (preg_match($pattern, $text, $m) && ($value = self::money($m[1]))) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Переигровка Альфы (03.11.2026, X6 № 2610041185: «Ваше предложение в сумме 5189000,00 является не актуальным.
     * Максимальная ставка 5500000,00. К рассмотрению принимаются предложения +5% или 50 000 руб.»): ставка у Альфы — новая
     * оценочная (04.11.2026, владелец), закупочная — плюс 5 % или 50 000 (`Pricing::rebid`). `Offers\Actions\DetectReprice`.
     */
    public static function topBid(string $text): ?int
    {
        return preg_match('/максимальн\w*\s+ставк\w*\D{0,15}?'.self::MONEY.'/ui', self::plain($text), $m) ? self::money($m[1]) : null;
    }

    /**
     * Т-Страхование отдаёт ТС дешевле закупочной («…, предлагаем забрать за 750 000») — взаимозачёт: разницей гасит долг
     * перед нами. Это сумма собственнику по ДКП (`offers.owner_price`), закупочная остаётся своей.
     */
    protected function ownerPrice(string $text): ?int
    {
        if (! preg_match('/забрать\s+за\s+'.self::MONEY.'/ui', self::plain($text), $m)) {
            return null;
        }

        return self::money($m[1]);
    }

    protected function location(string $text): ?string
    {
        // «Место расположения Иркутск» — так пишет Т-Страхование (13.10.2026).
        if (! preg_match('/(?:Местонахождение|Место\s+(?:расположения|нахождения))\s*[:–—-]?\s*(.+)/ui', self::plain($text), $m)) {
            return null;
        }
        $value = rtrim(trim(trim((string) preg_replace('/\s+/u', ' ', $m[1])), "*: \t\n\r\0\x0B"), ' .;,');

        return $value !== '' ? mb_substr($value, 0, 255) : null;
    }

    /**
     * Место подписями карточки убытка (Абсолют, 18.11.2026, У-001-542868/26/1): «Регион нахождения 47 - Ленинградская область»,
     * «Город нахождения Шушары» — и слитно после пересылки («Город нахожденияКемерово КомментарийТС в лизинге»). Города нет —
     * только регион. @return array{value: string, region?: string}|null
     */
    public static function place(string $text): ?array
    {
        $text = self::plain($text);
        $name = '[А-ЯЁ][а-яё]+(?:[ -][А-ЯЁ][а-яё]+){0,2}?';
        $city = preg_match('/Город\s+нахождения\s*:?\s*('.$name.')(?=\s*(?:Комментарий|Адрес|Примечание|Регион|[,.;]|$))/mu', $text, $m) ? $m[1] : null;
        $area = preg_match('/Регион\s+нахождения\s*:?\s*(?:\d{1,3}\s*[-–—]\s*)?([^\n]{3,60})/u', $text, $m) ? Region::inText($m[1]) : null;
        if (! $city && preg_match('/([А-ЯЁ][а-яё]+(?:ая|ий)\s+(?:область|край)|Республика\s+[А-ЯЁ][а-яё]+)\s+Город\s+нахождения/u', $text, $m)) {
            $area = Region::inText($m[1]);
        }
        if ($city) {
            return ['value' => $city] + ($area ? ['region' => $area->name] : []);
        }

        return $area ? ['value' => $area->name] : null;
    }

    /**
     * Город из фразы тела: «Авто в Череповце», «ТС находится в Нижнем Новгороде», «Местонахождение ТС – Москва»
     * (14.10.2026, Т-Страхование). Предложный падеж сводится к справочнику перебором окончаний (`nominative`).
     */
    public static function city(string $text): ?string
    {
        // «ТС в СПБ», «на стоянку в Питере», «ТС в Мск» (18.11.2026, AUT-26-842910) — разговорные имена двух столиц.
        $text = (string) preg_replace(['/(?<![а-яёА-ЯЁA-Za-z])(?:С-?Пб|Питере?)(?![а-яёА-ЯЁA-Za-z])/iu', '/(?<![а-яёА-ЯЁA-Za-z])Мск(?![а-яёА-ЯЁA-Za-z])/iu'], ['Санкт-Петербург', 'Москва'], self::plain($text));
        $lead = '(?<![а-яёА-ЯЁA-Za-z])(?i:авто(?:мобиль)?|ТС|машина|находится|расположен\w*|местонахождени\w*(?:\s+ТС)?|адрес\s+стоянки|место\s+(?:расположения|нахождения)(?:\s+ТС)?)';   // подпись — без регистра, имя места — с заглавной
        $place = '([А-ЯЁ][а-яё]+(?:[ -][А-ЯЁ][а-яё]+)?)';
        if (! preg_match_all('/'.$lead.'\s*[:–—-]?\s*(?:в|во|на)?\s+(?:г\.?\s*|городе\s+)?'.$place.'/u', $text, $all, PREG_SET_ORDER)) {
            return null;
        }
        foreach ($all as $m) {
            foreach (self::nominative($m[1]) as $name) {
                if ($city = Settlement::named($name)['name'] ?? null) {
                    return $city;
                }
            }
        }

        return null;
    }

    /**
     * Варианты имени в именительном: «Череповце» → Череповец, «Краснодаре» → Краснодар, «Москве» → Москва, «Казани» →
     * Казань, «Нижнем Новгороде» → Нижний Новгород. Как есть — первым: несклоняемые («Сочи», «Пермь»).
     *
     * @return list<string>
     */
    public static function nominative(string $phrase): array
    {
        $variants = static function (string $w): array {
            $out = [$w];
            if (preg_match('/^(.+?)(ом|ем)$/u', $w, $m)) {
                array_push($out, $m[1].'ий', $m[1].'ый');
            }
            if (preg_match('/^(.+)([еиу])$/u', $w, $m)) {
                $base = $m[1];
                array_push($out, $base, $base.'а', $base.'ь', $base.'я');
                if (preg_match('/^(.+)([цк])$/u', $base, $b)) {
                    array_push($out, $b[1].'е'.$b[2], $b[1].'о'.$b[2]);
                }
            }

            return array_values(array_unique($out));
        };
        $words = preg_split('/([ -])/u', $phrase, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$phrase];
        if (count($words) === 1) {
            return $variants($phrase);
        }
        $out = [];
        foreach ($variants($words[0]) as $first) {
            foreach ($variants($words[2]) as $second) {
                $out[] = $first.$words[1].$second;
            }
        }

        return array_values(array_unique([$phrase, ...$out]));
    }

    /** «Пробег 60 000», «пробег: 120000 км». */
    protected function mileage(string $text): ?int
    {
        // «пробег 115\n> 254 км» — число цитаты бывает разорвано переносом строки, разряды — через любой пробел.
        if (! preg_match('/пробег\w*\s*[:–—-]?\s*(\d{1,3}(?:\s\d{3})+|\d{1,7})(?!\d)/ui', self::plain($text), $m)) {
            return null;
        }
        $km = (int) preg_replace('/\D/u', '', $m[1]);

        return $km > 0 && $km < 3_000_000 ? $km : null;
    }

    protected function brandAndModel(string $text): array
    {
        if ($text === '') {
            return [null, null];
        }
        $head = (string) preg_replace('/\(.*$/us', '', $text);
        // VIN в теме — не часть модели: «Changan CS35 PLUS, LS5A3DKR7SA972302» (Энергогарант, 05.11.2026) давало модель
        // «CS35 PLUS, LS5A3…», а справочник от неё оставлял «CS35». Вырезаем VIN и слово «VIN» перед ним.
        $head = (string) preg_replace('/(?:\bVIN\s*:?\s*)?\b'.Patterns::VIN_CHARS.'\b/ui', ' ', $head);
        if (preg_match(self::YEAR, $head, $year, PREG_OFFSET_CAPTURE)) {
            $head = mb_substr($head, mb_strlen(mb_strcut($head, 0, $year[0][1] + strlen($year[0][0]))));
        } else {
            foreach ($this->matcher->findAll($head) as $code) {
                // Код в теме бывает кириллицей («У-001-…»), а найден он нормализованным — вырезаем по обеим азбукам.
                if (preg_match(Patterns::codeRegex($code), $head, $m, PREG_OFFSET_CAPTURE)) {
                    $head = substr($head, $m[0][1] + strlen($m[0][0]));
                }
            }
        }
        $head = mb_trim((string) preg_replace('/\s+/u', ' ', $head), " \t-–—,:;");
        do {
            $changed = false;
            foreach (self::STOP_WORDS as $word) {
                $pattern = '/^'.preg_quote($word, '/').'\s+/ui';
                if (preg_match($pattern, $head)) {
                    $head = trim((string) preg_replace($pattern, '', $head, 1));
                    $changed = true;
                }
            }
        } while ($changed);
        $head = trim((string) preg_replace('/\b(?:ч\.?\s*\d+|часть\s*\d+)\b/ui', ' ', $head));

        return $this->splitBrandModel($head);
    }

    protected function stripMarkdown(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[*_]+/u', '', $value)));
    }

    protected function splitBrandModel(string $text): array
    {
        $head = mb_trim($this->stripMarkdown($text), " \t*_—–-:;,.");
        if ($head === '') {
            return [null, null];
        }
        $words = explode(' ', $head);
        $brand = array_shift($words);
        $model = implode(' ', $words);

        return [$brand, $model !== '' ? $model : null];
    }
}

<?php

namespace App\Mail\Extraction;

use App\Cars\Car;
use App\Cars\Names;
use App\Cars\Settlement;
use App\Cars\Vin\Vin;
use App\Mail\Extraction\Templates\Generic;
use App\Mail\Extraction\Templates\Template;
use App\Mail\Scope;
use App\Offers\LegacyClaim;
use App\Support\Phone;
use App\Vendors\Vendor;

/**
 * Машина из письма с предложением (offer@): настоящий отправитель → вендор по адресу или домену → его шаблон
 * разбора, дальше — как у парковки (`ParkExtractor`): марка только из словаря (`Names`), машина и город из темы по
 * кускам («473697-26 XCITE X-CROSS 8 Самара»), документы во вложениях (акт, договор комиссии, оценка с торгов,
 * исходное письмо .eml) — `AttachmentReader`. Письма идут пересылкой сотрудника: тема и отправитель — из цитаты.
 */
final class Extractor
{
    public function __construct(private ?AttachmentReader $reader = null) {}

    public function extract(?string $subject, ?string $body, ?string $fromEmail = null, ?\DateTimeInterface $on = null, iterable $attachments = []): array
    {
        if (Intent::isService($subject, $fromEmail)) {
            return [];
        }
        $text = QuotationStripper::strip($body);
        $sender = QuotationStripper::forwardedSender($body) ?? $fromEmail;
        $vendor = Vendor::forSender($sender, Scope::Offers);
        $class = $vendor?->parser?->templateClass() ?? Generic::class;
        /** @var Template $template */
        $template = new $class;
        $fields = $template->extract(trim((string) $subject), $text);
        $fields += Template::common(trim((string) $subject), $text, $on);
        // Контакт — кто писал сам, а не наш человек, что переслал первым (`QuotationStripper::forwardedBody`).
        if (isset($fields['contact_name']) && ($name = QuotationStripper::forwardedName($body))) {
            $fields['contact_name']['value'] = $name;
        }
        $topic = Patterns::cleanSubject(QuotationStripper::forwardedSubject($body) ?? $subject);

        $this->car($fields, $topic);
        // Тема с регионом и селом («Вывоз ГОТС по делу 106123/2026, Ростовская обл. с. Дубовское», 18.11.2026): города там
        // нет, а место есть — адресом (`Settlement::inAddress`); регион к имени добавят `FillFromLetter` и `PromoteCandidate`.
        // Посёлок без типа («LADA Vesta Никель (Мурманская обл.)») — слово темы кириллицей с заглавной, что есть в этом регионе.
        if (! isset($fields['city']) && ($area = \App\Cars\Region::inText($topic))) {
            $place = Settlement::inAddress($topic);
            if (! $place || $place['name'] === $area->name) {
                preg_match_all('/(?<![\p{L}\-])[А-ЯЁ][а-яё]{2,}(?:-[А-ЯЁ][а-яё]+)*(?![\p{L}\-])/u', $topic, $words);
                $place = collect(array_reverse($words[0]))->reject(fn ($w) => mb_stripos($area->name, mb_substr($w, 0, 5)) !== false)
                    ->map(fn ($w) => Settlement::named($w, $area))->first(fn ($p) => $p && $p['name'] !== $area->name);
            }
            if ($place) {
                $fields['city'] = ['value' => $place['name'], 'source' => 'subject'];
            }
        }
        // Город из тела («Авто в Череповце») — только когда тема его не дала: тема у Совкомбанка точнее.
        if (! isset($fields['city']) && ($city = Template::city($text))) {
            $fields['city'] = ['value' => $city, 'source' => 'body'];
        }
        // Подписи «Город нахождения» / «Регион нахождения» (Абсолют) — с регионом: село без него не найти.
        if (! isset($fields['city']) && ($place = Template::place($text))) {
            $fields['city'] = $place + ['source' => 'body'];
        }
        // Места нет нигде, а регион в теме есть («… Самарская обл.») — хотя бы он (18.11.2026, владелец: «лучше регион, чем
        // пустота»): в справочнике регионы — тоже места; город из документа потом его уточнит (`Settlement::refines`).
        if (! isset($fields['city']) && ($area = \App\Cars\Region::inText($topic)) && Settlement::named($area->name)) {
            $fields['city'] = ['value' => $area->name, 'source' => 'subject'];
        }
        $this->bareCode($fields, $topic, collect($attachments)->pluck('filename')->filter()->all());
        $guessed = $this->body($fields, $text);
        // Сумма письма — уже оценочная (`max_bid`, ИНСАЙТ): та же сумма с «руб.» закупочной не становится.
        if ($guessed && isset($fields['max_bid'])) {
            unset($fields['floor_price']);
        }
        $documents = $this->documents($attachments);
        // Письмо о нескольких ТС: поля документов — у каждой свои (`cars`), в общие поля письма не идут.
        if ($cars = self::cars($documents)) {
            $fields['cars'] = ['value' => $cars, 'source' => 'file'];
            $documents = [];
        }
        foreach (self::merged($documents) as $field => $value) {
            // Цена документа с подписью («назначает цену», «стоимость … составляет») важнее догадки по голой сумме в
            // тексте (07.11.2026, 641546/2026: в пересланной переписке одна сумма — выплата 880 000, в договоре — 260 000).
            if ($field === 'floor_price' && $guessed) {
                $fields[$field] = $value;

                continue;
            }
            $fields[$field] ??= $value;
        }
        if ($vendor) {
            $fields['vendor_id'] = ['value' => $vendor->id, 'source' => 'sender'];
            $fields['vendor'] = ['value' => $vendor->name, 'source' => 'sender'];
        }
        $fields['sender'] = ['value' => $sender, 'source' => 'sender'];

        return $fields;
    }

    /**
     * Номер без года («Вывоз ГОТС 771027 г Кемерово», «1188064 Exeed VX Тольятти» — так Совкомбанк пишет в теме): номер
     * с годом берём из таблицы Кати или предложений, если такой ровно один. Нет там — из имён вложений: «Вывоз тс убыток
     * 837110 Саров» с «Договор комиссии 837110-26.docx» (04.11.2026, Kaiyi X7 ждал в «Из писем»), если год в них один.
     * Иначе номера нет — угадывать год нельзя.
     *
     * @param  list<string>  $files
     */
    private function bareCode(array &$fields, string $topic, array $files = []): void
    {
        if (isset($fields['code']) || ! preg_match('/(?:^|ГОТС|делу|дело|убыт\w*|уб\.?)\s*№?\s*(\d{5,7})(?![\d\/-])/ui', trim($topic), $m)) {
            return;
        }
        $like = $m[1].'/%';
        $codes = LegacyClaim::where('claim_ref', 'like', $like)->pluck('claim_ref')
            ->merge(Car::where('claim_ref', 'like', $like)->where('is_demo', false)->pluck('claim_ref'))
            ->map(fn ($c) => Code::normalize($c))->unique()->values();
        if ($codes->isEmpty()) {
            $codes = collect($files)->map(fn ($f) => preg_match('/(?<!\d)'.$m[1].'\s*[\/-]\s*((?:20)?\d{2})(?!\d)/u', (string) $f, $y) ? Code::normalize($m[1].'/'.$y[1]) : null)
                ->filter()->unique()->values();
        }
        if ($codes->count() === 1) {
            $fields['code'] = ['value' => $codes[0], 'source' => 'subject'];
        }
    }

    /**
     * Марка — только та, что есть в словаре: у шаблона «первое слово темы» бывает «Fwd», «на», «Вывоз».
     * Нет марки — ищем её в теме после номера; хвост после модели — город («Самара», «г. Челябинск (обл.)»).
     */
    private function car(array &$fields, string $topic): void
    {
        if (isset($fields['brand'])) {
            $found = Names::find(trim($fields['brand']['value'].' '.($fields['model']['value'] ?? '')));
            if ($found) {
                $fields['brand']['value'] = $found['brand']->name;
                $fields['model'] = ['value' => $found['model'] ?: ($fields['model']['value'] ?? null), 'source' => $fields['brand']['source']];
                if ($fields['model']['value'] === null) {
                    unset($fields['model']);
                }
            } else {
                unset($fields['brand'], $fields['model']);
            }
        }
        // Номера («473697-26», «AUT-26-530378», «Z691/046/03165/26») и служебные слова темы — не машина.
        $clean = (string) preg_replace(['/\S*\d[\d\/\-]{4,}\S*/u', '/\b(?:на\s+вывоз|вывоз\w*|по\s+делу|ГОТС|ТС)\b/ui'], ' ', $topic);
        $found = Names::find($clean);
        if (! $found) {
            // Машины в теме нет («на вывоз 677209-2026 : г Реутов Московская обл») — город всё равно там.
            if ($city = self::cityIn($clean)) {
                $fields['city'] ??= ['value' => $city, 'source' => 'subject'];
            }

            return;
        }
        [$model, $city] = $this->cityTail((string) $found['model'], (string) $found['after']);
        if (! isset($fields['brand'])) {
            $fields['brand'] = ['value' => $found['brand']->name, 'source' => 'subject'];
            if ($model !== '') {
                $fields['model'] = ['value' => $model, 'source' => 'subject'];
            }
        }
        if ($city) {
            $fields['city'] ??= ['value' => $city, 'source' => 'subject'];
        }
    }

    /**
     * Город в хвосте темы. Модели нет в справочнике — словарь отдаёт всё после марки моделью («Lx Магнитогорск»):
     * последнее слово, которое есть среди городов, уходит из модели в город.
     *
     * @return array{0: string, 1: ?string}
     */
    private function cityTail(string $model, string $after): array
    {
        $tail = trim((string) preg_replace('/\([^)]*\)|\b(?:г|гор)\.?\s+/u', ' ', $after));
        if ($tail !== '' && ($city = self::settlement($tail))) {
            return [$model, $city];
        }
        $words = preg_split('/\s+/u', trim($model)) ?: [];
        for ($n = min(2, count($words) - 1); $n >= 1; $n--) {
            $guess = implode(' ', array_slice($words, -$n));
            if ($city = self::settlement($guess)) {
                return [implode(' ', array_slice($words, 0, -$n)), $city];
            }
        }

        return [$model, self::cityIn($tail)];
    }

    /** Город из справочника среди слов строки — с конца, по два слова и по одному. */
    private static function cityIn(string $text): ?string
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}\-]+/u', $text) ?: [], fn ($w) => mb_strlen($w) > 2));
        for ($i = count($words) - 1; $i >= 0; $i--) {
            foreach ([2, 1] as $n) {
                if ($i - $n + 1 >= 0 && ($city = self::settlement(implode(' ', array_slice($words, $i - $n + 1, $n))))) {
                    return $city;
                }
            }
        }

        return null;
    }

    /** Город справочника по имени (`Settlement::named`). */
    public static function settlement(string $name): ?string
    {
        return Settlement::named($name)['name'] ?? null;
    }

    /**
     * Цена без подписи шаблона: сумма с «руб / р. / ₽» в своих словах письма — голой строкой («1 259 990 руб.», так пишет
     * Совкомбанк) или внутри фразы. Берётся, только если разная сумма одна; пробег, «забрать за» (это `owner_price`)
     * и даты не в счёт; выплата, возмещение и страховая сумма — деньги страхователя, не цена машины (07.11.2026, 641546/2026:
     * «выплату страхового в неоспариваемой части, в размере 880 000 руб.» стала закупочной вместо 260 000).
     * true — цена угадана здесь: подписанная цена документа её заменит.
     */
    private function body(array &$fields, string $text): bool
    {
        $guessed = false;
        $plain = Template::plain($text);
        if (! isset($fields['floor_price']) && preg_match_all('/(?<![\d.,])'.Template::MONEY.'\s*(?:руб|р\.|₽)/u', $plain, $m, PREG_OFFSET_CAPTURE)) {
            $prices = [];
            foreach ($m[1] as [$digits, $at]) {
                $before = mb_strtolower(mb_strcut($plain, max(0, $at - 60), min(60, $at)));   // смещение в байтах — режем по буквам
                $sentence = preg_split('/[.!?\n](?=\s)/u', mb_strtolower(mb_strcut($plain, max(0, $at - 240), min(240, $at))));
                // Сумма, за которой «на момент страхования», «полис», — страховая стоимость (18.11.2026, Росгосстрах: «Стоимость
                // авто 13 000 000 руб. Пробег на момент страхования…» встала бы закупочной).
                $after = mb_strtolower(mb_strcut($plain, $at, 140));
                if (preg_match('/(пробег\w*|забрать\s+за|км)\s*[:–—-]?\s*$/u', $before)
                    || preg_match('/выплат|возмещени|страхов\w*\s+сумм/u', (string) end($sentence))
                    || preg_match('/страхован|полис/u', $after)) {
                    continue;
                }
                if ($value = Template::money($digits)) {
                    $prices[$value] = true;
                }
            }
            if (count($prices) === 1) {
                $fields['floor_price'] = ['value' => array_key_first($prices), 'source' => 'body'];
                $guessed = true;
            }
        }
        if (! isset($fields['floor_price']) && ($bare = Template::barePrice($text))) {
            $fields['floor_price'] = ['value' => $bare, 'source' => 'body'];
            $guessed = true;
        }
        if (preg_match('/готов\w*\s+к\s+передаче\s*[–—:\-]?\s*('.Patterns::PHONE.')\s*([А-ЯЁ][а-яё]+(?:\s+[А-ЯЁ][а-яё]+){0,2})?/u', $text, $m)) {
            $phone = Phone::normalize($m[1]);
            $fields['insured_phone'] ??= ['value' => $phone ? Phone::format($phone) : trim($m[1]), 'source' => 'body'];
            if (! empty($m[2])) {
                $fields['insured_name'] ??= ['value' => trim($m[2]), 'source' => 'body'];
            }
            $fields['request'] ??= ['value' => 'tow', 'source' => 'body'];
        }

        return $guessed;
    }

    /**
     * Поля каждого вложения: сначала акт и договор (там данные ПТС), потом оценка, потом исходное письмо.
     *
     * @return list<array<string, array{value: mixed, source: string}>>
     */
    private function documents(iterable $attachments): array
    {
        if (! $this->reader) {
            return [];
        }
        $rank = fn ($a) => match (true) {
            (bool) preg_match('/акт|договор/ui', (string) $a->filename) => 0,
            str_ends_with(mb_strtolower((string) $a->filename), '.pdf') => 1,
            default => 2,
        };

        return collect($attachments)->reject(fn ($a) => $a->is_inline)->sortBy($rank)->values()->map(fn ($a) => $this->reader->read($a))->filter()->values()->all();
    }

    /** Поля документов одной ТС: первое непустое. */
    private static function merged(array $documents): array
    {
        $fields = [];
        foreach ($documents as $read) {
            $fields += $read;
        }

        return $fields;
    }

    /**
     * Документы о разных ТС в одном письме (30.12.2026, Совкомбанк «ОПЛАТА ТС»: протоколы Howo 526343/2026 и Geely 487414/2026 —
     * черновик встал с VIN и ценой Howo и номером Geely, вторая ТС пропала): у документов свои номера убытка и свои VIN. Документ
     * без номера — к ТС с его VIN. Один номер или один VIN на всех — письмо об одной ТС, пусто.
     *
     * @return list<array<string, array{value: mixed, source: string}>> поля каждой ТС
     */
    private static function cars(array $documents): array
    {
        $vin = fn (array $read) => strtoupper((string) ($read['vin']['value'] ?? ''));
        $cars = [];
        foreach ($documents as $read) {
            if (($key = Code::key($read['code']['value'] ?? null)) && Vin::full($vin($read))) {
                $cars[$key] = ($cars[$key] ?? []) + $read;
            }
        }
        $vins = array_map($vin, array_values($cars));
        foreach ($vins as $i => $one) {
            foreach (array_slice($vins, $i + 1) as $other) {
                if (levenshtein($one, $other) <= 2) {
                    return [];
                }
            }
        }
        if (count($cars) < 2) {
            return [];
        }
        foreach ($documents as $read) {
            foreach ($cars as $key => $car) {
                if (! isset($read['code']) && $vin($read) !== '' && $vin($read) === $vin($car)) {
                    $cars[$key] += $read;
                }
            }
        }

        return array_values($cars);
    }

    /** Код убытка с машиной — уже оффер; машина с ценой — тоже. Переписка по существующему офферу отсекается снаружи. */
    public static function looksLikeOffer(array $fields): bool
    {
        if (isset($fields['cars'])) {
            return true;
        }
        $hasCar = isset($fields['vin']) || isset($fields['plate']) || isset($fields['brand']);
        $hasCode = isset($fields['code']);

        return ($hasCode && $hasCar) || ($hasCar && (isset($fields['floor_price']) || isset($fields['max_bid'])));
    }
}

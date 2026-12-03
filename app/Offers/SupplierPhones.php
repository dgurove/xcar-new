<?php

namespace App\Offers;

use App\Cars\Car;
use App\Cars\OwnerContacts;
use App\Mail\Extraction\Patterns;
use App\Mail\Extraction\QuotationStripper;
use App\Mail\Extraction\Signature;
use App\Mail\Message;
use App\Mail\Parser;
use App\Mail\Scope;
use App\Support\Phone;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Номера сотрудников поставщиков — менеджеру никогда (03.12.2026, сделка 578: «Тел. 8 (995) 303-75-81» из подписи Марины
 * Кардышевой, Т-Страхование, встал первым контактом владельца, менеджер позвонил ей; владелец: «контакт из подписи ни в коем
 * случае никогда не должен попадать к менеджеру — он уйдёт с ними напрямую работать»).
 *
 * Реестр `supplier_phones`, четыре источника: подпись письма поставщика (`Signature`, по имени отправителя и «С уважением»),
 * номер в двух строках от адреса поставщика (подпись в цитате: «Тел.» над «E-mail: …@tinsurance.ru»), один номер в своих словах
 * писем поставщика по трём и более машинам вне строк о клиенте (`letter_phones`; стоянка, отдел — клиент с двумя машинами и
 * «Контактное лицо» не в счёт), руками («Номер сотрудника поставщика»).
 * Пополняет `learn` при каждом письме поставщика (`OnMessage`), разово — `offers:supplier-phones`. Номера сотрудников XCAR сюда
 * не идут: им можно звонить, их отсекает `User::staffContacts`.
 *
 * Стена — на каждом пути к менеджеру: контакты владельца (`OwnerContacts::clean` — чтение и запись), прежние поля машины
 * (`Car::saving`, чистка при пополнении — `purge`), ручной ввод (`rule`), предложения из письма (`OwnerPhones`,
 * `Disclosures`), показ менеджеру (`Disclose`, `EditDisclosure` — `guard`), сообщение сотрудника в чат (`PostMessage`),
 * сообщение от площадки (`PlatformMessage` — `scrub`).
 */
final class SupplierPhones
{
    public const SIGNATURE = 'signature';

    public const EMAIL = 'email';

    public const REPEAT = 'repeat';

    public const MANUAL = 'manual';

    public const SOURCES = [self::SIGNATURE => 'подпись письма', self::EMAIL => 'рядом с почтой поставщика', self::REPEAT => 'в письмах по разным машинам', self::MANUAL => 'отметили руками'];

    private const CACHE = 'supplier-phones';

    /** Строк вокруг адреса поставщика, где номер — его. */
    private const NEAR = 2;

    /** Бесплатные ящики: домен отправителя на них — не домен поставщика. */
    private const PUBLIC_DOMAINS = ['mail.ru', 'bk.ru', 'inbox.ru', 'list.ru', 'internet.ru', 'gmail.com', 'googlemail.com', 'yandex.ru',
        'ya.ru', 'yandex.com', 'yandex.by', 'yandex.kz', 'rambler.ru', 'icloud.com', 'me.com', 'outlook.com', 'hotmail.com', 'live.com', 'yahoo.com', 'proton.me', 'protonmail.com'];

    /** @var array<string, string>|null */
    private static ?array $memo = null;

    private static int $memoAt = 0;

    /** Весь реестр: номер («79953037581») → поставщик словом (или пусто). Память процесса на 5 с поверх кэша на минуту. */
    public static function all(): array
    {
        if (self::$memo === null || time() - self::$memoAt >= 5) {
            self::$memo = Cache::remember(self::CACHE, 60, fn () => self::known());
            self::$memoAt = time();
        }

        return self::$memo;
    }

    /**
     * Реестр и то, что о поставщиках и так известно: контакты вендоров (`vendor_contacts`), контакты филиала подписания
     * (`vendors.signing_office`), сотрудники поставщика на b2b (`Role::Supplier`). Сотрудники XCAR — нет.
     *
     * @return array<string, string>
     */
    private static function known(): array
    {
        $names = DB::table('vendors')->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
        $out = [];
        $put = function (?string $raw, $vendorId) use (&$out, $names) {
            ($n = Phone::normalize((string) $raw)) && ! isset($out[$n]) && $out[$n] = $vendorId !== null ? ($names[$vendorId] ?? '') : '';
        };
        foreach (DB::table('supplier_phones')->get(['phone', 'vendor_id']) as $r) {
            $put($r->phone, $r->vendor_id);
        }
        foreach (DB::table('vendor_contacts')->whereNotNull('phone')->get(['phone', 'vendor_id']) as $r) {
            foreach (Phone::list((string) $r->phone) as $p) {
                $put($p, $r->vendor_id);
            }
        }
        foreach (DB::table('vendors')->whereNotNull('signing_office')->get(['id', 'signing_office']) as $v) {
            foreach ((array) (json_decode((string) $v->signing_office, true)['contacts'] ?? []) as $c) {
                $put($c['phone'] ?? null, $v->id);
            }
        }
        foreach (User::withRole(Role::Supplier)->whereNotNull('phone')->get(['phone', 'vendor_id']) as $u) {
            $put($u->phone, $u->vendor_id);
        }

        return array_diff_key($out, array_flip(User::staffContacts()['phones']));
    }

    /** @var array<string, list<string>> номера письма (`ofLetter`) по «id:updated_at» */
    private static array $letters = [];

    public static function forget(): void
    {
        Cache::forget(self::CACHE);
        self::$memo = null;
        self::$letters = [];
    }

    /** Номер — сотрудника поставщика. Любой вид записи: «8 (995) 303-75-81», «+7 995…», «79953037581». */
    public static function has(?string $phone): bool
    {
        $n = Phone::normalize((string) $phone);

        return $n !== null && array_key_exists($n, self::all());
    }

    /** «сотрудника Т-Страхование» / «сотрудника поставщика» — для ошибок. */
    public static function whose(?string $phone): string
    {
        $name = self::all()[Phone::normalize((string) $phone) ?? ''] ?? '';

        return 'сотрудника '.($name !== '' ? $name : 'поставщика');
    }

    /** Номера реестра в тексте (и `$extra` — номера подписи письма), нормализованными. @return list<string> */
    public static function inText(?string $text, array $extra = []): array
    {
        $out = [];
        foreach (Patterns::phones((string) $text) as $p) {
            $n = Phone::normalize($p);
            if ($n && (array_key_exists($n, self::all()) || in_array($n, $extra, true))) {
                $out[$n] = $n;
            }
        }

        return array_values($out);
    }

    /** Текст без номеров реестра (и `$extra`): номер вырезается, строка из одного «Тел.:» — тоже. */
    public static function scrub(string $text, array $extra = []): string
    {
        if (! self::inText($text, $extra)) {
            return $text;
        }
        $text = (string) preg_replace_callback('/'.Patterns::PHONE.'/u', function ($m) use ($extra) {
            $n = Phone::normalize($m[0]);

            return $n && (array_key_exists($n, self::all()) || in_array($n, $extra, true)) ? '' : $m[0];
        }, $text);
        $text = (string) preg_replace('/^[ \t]*(?:(?:моб|раб|тел|телефон|phone|tel|mob)\.?[ \t]*:?[ \t,;]*)+$/imu', '', $text);

        return trim((string) preg_replace("/\n{3,}/u", "\n\n", $text));
    }

    /**
     * Показ менеджеру не уходит, если в нём номер поставщика: пункты `Disclose` (телефон, имя, адрес, текст) — любой вид.
     *
     * @param  list<array{kind: string, value: string}>  $items
     */
    public static function guard(array $items, array $fields = ['view', 'disclose']): void
    {
        foreach ($items as $i) {
            if (($i['kind'] ?? null) === 'file') {
                continue;
            }
            foreach (self::inText((string) ($i['value'] ?? '')) as $n) {
                throw ValidationException::withMessages(array_fill_keys($fields, self::refusal($n)));
            }
        }
    }

    /** Текст менеджеру с номером поставщика — ошибкой (чат сделки, «Сообщение менеджеру»). */
    public static function guardText(?string $text, array $fields = ['text']): void
    {
        self::guard([['kind' => 'text', 'value' => (string) $text]], $fields);
    }

    /**
     * Номера реестра в тексте файла (PDF, Word — прочитанное или текстовый слой, `DocumentText::layer`): в «Показать из письма» такой
     * файл сам не отмечается и подписан красным. Картинки без прочитанного текста не читаются (OCR здесь не запускаем).
     *
     * @return list<string>
     */
    public static function inFile(\Spatie\MediaLibrary\MediaCollections\Models\Media|\App\Mail\Attachment $file): array
    {
        try {
            $scan = $file instanceof \App\Mail\Attachment ? $file : new \App\Mail\Scan\Paper($file);
            $text = \App\Mail\Extraction\DocumentText::cached($scan)
                ?? (str_starts_with((string) $scan->scanMime(), 'image/') ? null : \App\Mail\Extraction\DocumentText::layer($scan));
        } catch (\Throwable) {
            return [];
        }

        return $text ? self::inText($text) : [];
    }

    /** Сообщение сотрудника в чат с менеджером или покупателем (`PostMessage`, `EditMessage`): номер поставщика — ошибкой. */
    public static function guardChat(\App\Chats\Chat $chat, ?User $by, ?string $text): void
    {
        $other = $chat->user;
        if ($by?->canEditDeals() && $other && $other->id !== $by->id && ! $other->canEditDeals()) {
            self::guardText($text);
        }
    }

    private static function refusal(string $n): string
    {
        return 'Телефон '.self::whose($n).' '.Phone::format($n).' менеджеру не показываем, уберите его';
    }

    /** Правило поля телефона (ручной ввод): номер поставщика — ошибкой, молча не теряется. */
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            foreach ((array) $value as $v) {
                foreach (is_array($v) ? [$v['phone'] ?? null] : Phone::list((string) $v) as $p) {
                    if (self::has((string) $p)) {
                        $fail('Это телефон '.self::whose((string) $p).', владельцу его не пишем');

                        return;
                    }
                }
            }
        };
    }

    /**
     * Номера письма поставщика, что точно его сотрудники: подпись своих слов и номера в двух строках от адреса поставщика по всему
     * тексту с цитатами (строки заголовков «От:», «Кому:», «Копия:» не в счёт — под ними чужие слова). Сотрудники XCAR — нет.
     *
     * @return list<string> нормализованные
     */
    public static function ofLetter(Message $m): array
    {
        if (! $m->isFromVendor()) {
            return [];
        }
        // Одно письмо спрашивают несколько мест за запрос (`OwnerPhones`, `Disclosures`, `FillFromLetter`): память процесса.
        $key = $m->id ? $m->id.':'.$m->updated_at?->getTimestamp() : null;
        if ($key && isset(self::$letters[$key])) {
            return self::$letters[$key];
        }
        count(self::$letters) > 200 && self::$letters = [];
        $out = [];
        $put = function (string $raw) use (&$out) {
            ($n = Phone::normalize($raw)) && $out[$n] = $n;
        };
        // Номера тела своих слов над найденной подписью — не её (контакт клиента строкой над «Ольга Петрова / o.petrova@…»): окну
        // у адреса поставщика их не отдаём.
        $told = [];
        foreach ([$m->ownText(), $m->replyText()] as $own) {
            [$head, $sign] = Signature::split($own, $m->from_name);
            foreach (Patterns::phones($sign) as $p) {
                $put($p);
            }
            if (trim((string) $sign) !== '') {
                foreach (Patterns::phones($head) as $p) {
                    ($n = Phone::normalize($p)) && $told[$n] = true;
                }
            }
        }
        $signed = $out;
        $body = $m->text_body ?: app(Parser::class)->htmlToText((string) $m->html_body);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $body) ?: []), fn ($l) => $l !== ''));
        $emails = self::supplierEmails($m, $body);
        foreach ($lines as $i => $line) {
            if (preg_match(QuotationStripper::HEADER_LINE, $line) || ! preg_match_all('/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/u', $line, $found)) {
                continue;
            }
            if (! array_filter($found[0], fn ($e) => self::isSupplierEmail(mb_strtolower($e), $emails))) {
                continue;
            }
            for ($j = max(0, $i - self::NEAR); $j <= min(count($lines) - 1, $i + self::NEAR); $j++) {
                if (! preg_match(QuotationStripper::HEADER_LINE, $lines[$j]) && ! preg_match(self::CLIENT, $lines[$j])) {
                    foreach (Patterns::phones($lines[$j]) as $p) {
                        $n = Phone::normalize($p);
                        $n && (isset($signed[$n]) || ! isset($told[$n])) && $put($p);
                    }
                }
            }
        }
        $out = array_values(array_diff($out, User::staffContacts()['phones']));

        return $key ? self::$letters[$key] = $out : $out;
    }

    /** Строка о клиенте: номер в ней — владельца или его человека, хоть и по нескольким машинам (у клиента бывает их несколько). */
    private const CLIENT = '/клиент|собственник|владел|страховател|контактн\w*\s+лиц|водител|получател|покупател|ФИО/iu';

    /** Машин, по которым номер встретился в своих словах писем поставщика, — с этого числа он сотрудника (стоянка, отдел). */
    public const REPEAT_CARS = 3;

    /**
     * Номера своих слов письма — без подписи, номеров поставщика и строк о клиенте («Тел. клиента», «Контактное лицо»): их счёт по
     * машинам — повтор. @return list<string>
     */
    public static function ownWords(Message $m, ?array $signed = null): array
    {
        $signed ??= self::ofLetter($m);
        $out = [];
        foreach (preg_split('/\R/u', Signature::cut($m->replyText(), $m->from_name)) ?: [] as $line) {
            if (preg_match(self::CLIENT, $line)) {
                continue;
            }
            foreach (Patterns::phones($line) as $p) {
                $n = Phone::normalize($p);
                $n && ! in_array($n, $signed, true) && $out[$n] = $n;
            }
        }

        return array_values(array_diff($out, User::staffContacts()['phones']));
    }

    /**
     * Письмо поставщика пришло: номера подписи и у его адреса — в реестр, номера своих слов — в `letter_phones` по машине, и номер,
     * что уже стоял в письмах по другой машине, — в реестр повтором. Ответ — добавленные.
     *
     * @return list<string>
     */
    public static function learn(Message $m, ?int $carId = null): array
    {
        if (! $m->isFromVendor() || $m->isAutomatic()) {
            return [];
        }
        $vendor = self::vendorOf($m);
        $added = [];
        $signed = self::ofLetter($m);
        foreach ($signed as $n) {
            self::add($n, $vendor, self::source($m, $n), $m) && $added[] = $n;
        }
        $own = self::ownWords($m, $signed);
        DB::table('letter_phones')->where('message_id', $m->id)->delete();
        if ($own) {
            DB::table('letter_phones')->insertOrIgnore(array_map(fn ($n) => ['message_id' => $m->id, 'phone' => $n, 'car_id' => $carId], $own));
        }
        foreach ($own as $n) {
            if ($carId && self::repeats($n)) {
                self::add($n, $vendor, self::REPEAT, $m) && $added[] = $n;
            }
        }

        return $added;
    }

    /** Номер в своих словах писем поставщика по `REPEAT_CARS` и более машинам. */
    public static function repeats(string $phone): bool
    {
        return DB::table('letter_phones')->where('phone', $phone)->whereNotNull('car_id')->distinct()->count('car_id') >= self::REPEAT_CARS;
    }

    /**
     * В реестр. Новый номер сразу уходит из контактов машин (`purge`). Сотрудник XCAR — нет. Ответ — добавлен ли.
     */
    public static function add(string $phone, ?int $vendorId, string $source, ?Message $m = null, ?User $by = null): bool
    {
        $n = Phone::normalize($phone);
        if (! $n || in_array($n, User::staffContacts()['phones'], true)) {
            return false;
        }
        $added = DB::table('supplier_phones')->insertOrIgnore([
            'phone' => $n, 'vendor_id' => $vendorId, 'source' => $source, 'message_id' => $m?->id,
            'sender' => $m ? mb_substr(trim(($m->from_name ? $m->from_name.' ' : '').'<'.$m->from_email.'>'), 0, 255) : null,
            'user_id' => $by?->id, 'created_at' => now(), 'updated_at' => now(),
        ]) > 0;
        if ($added) {
            self::forget();
            self::purge($n, $by);
        }

        return $added;
    }

    /**
     * Снять отметку (только админ, «Настройки → Номера поставщиков»): номер снова контакт, а что `purge` убрал из машин — на место,
     * если машина его с тех пор не получила сама. Ответ — сколько машин вернули.
     */
    public static function remove(string $phone, ?User $by = null): int
    {
        $n = Phone::normalize($phone) ?? $phone;
        $row = DB::table('supplier_phones')->where('phone', $n)->first(['purged']);
        DB::table('supplier_phones')->where('phone', $n)->delete();
        self::forget();
        $back = 0;
        foreach ((array) json_decode((string) ($row->purged ?? ''), true) as $was) {
            $car = Car::find($was['car'] ?? 0);
            if (! $car || in_array($n, array_map(fn ($c) => Phone::normalize((string) ($c['phone'] ?? '')), OwnerContacts::of($car)), true)) {
                continue;
            }
            $list = (array) ($car->insured_contacts ?? []);
            if ($list || ! empty($was['rows'])) {
                foreach ((array) ($was['rows'] ?? []) as $r) {
                    array_splice($list, min((int) ($r['at'] ?? 0), count($list)), 0, [['name' => $r['name'] ?? null, 'phone' => $r['phone'] ?? null]]);
                }
                $car->insured_contacts = $list;
            }
            foreach (['insured_phone', 'insured_phone2'] as $col) {
                ! empty($was[$col]) && blank($car->getAttributes()[$col] ?? null) && $car->{$col} = $was[$col];
            }
            if ($car->isDirty()) {
                $car->save();
                $back++;
                Offer::withoutGlobalScopes()->where('car_id', $car->id)->get()
                    ->each(fn (Offer $o) => $o->log(OfferEventType::Note, $by, ['text' => 'Вернули в контакты владельца телефон '.Phone::format($n).': отметку «сотрудник поставщика» сняли']));
            }
        }

        return $back;
    }

    /** Машины, где номер стоит в контактах владельца (в любом виде записи). @return \Illuminate\Support\Collection<int, Car> */
    public static function cars(string $phone): \Illuminate\Support\Collection
    {
        $tail = substr((string) Phone::normalize($phone), 1);
        if (strlen($tail) !== 10) {
            return collect();
        }
        $digits = fn (string $col) => "right(regexp_replace(coalesce($col, ''), '\\D', '', 'g'), 10) = ?";

        return Car::query()->where(fn ($q) => $q->whereRaw($digits('insured_phone'), [$tail])->orWhereRaw($digits('insured_phone2'), [$tail])
            ->orWhereRaw("exists (select 1 from jsonb_array_elements(case when jsonb_typeof(insured_contacts) = 'array' then insured_contacts else '[]'::jsonb end) c where ".$digits("c->>'phone'").')', [$tail]))
            ->get();
    }

    /** Номер — из контактов владельца всех машин, в «Историю» предложений машины. Ответ — сколько машин почищено. */
    public static function purge(string $phone, ?User $by = null): int
    {
        $n = (string) Phone::normalize($phone);
        $cars = self::cars($n);
        $purged = [];
        foreach ($cars as $car) {
            // Что убираем — в запись реестра: «Снять отметку» вернёт (`remove`).
            $was = ['car' => $car->id, 'rows' => []];
            foreach (array_values((array) ($car->insured_contacts ?? [])) as $i => $c) {
                is_array($c) && Phone::normalize((string) ($c['phone'] ?? '')) === $n && $was['rows'][] = ['at' => $i, 'name' => $c['name'] ?? null, 'phone' => $c['phone'] ?? null];
            }
            foreach (['insured_phone', 'insured_phone2'] as $col) {
                Phone::normalize((string) ($car->getAttributes()[$col] ?? '')) === $n && $was[$col] = $car->getAttributes()[$col];
            }
            $purged[] = $was;
            self::clean($car);
            Offer::withoutGlobalScopes()->where('car_id', $car->id)->get()
                ->each(fn (Offer $o) => $o->log(OfferEventType::Note, $by, ['text' => 'Убрали из контактов владельца телефон '.self::whose($n).' '.Phone::format($n)]));
        }

        if ($purged) {
            $row = DB::table('supplier_phones')->where('phone', $n)->first(['purged']);
            $row && DB::table('supplier_phones')->where('phone', $n)
                ->update(['purged' => json_encode([...(array) json_decode((string) $row->purged, true), ...$purged], JSON_UNESCAPED_UNICODE)]);
        }

        return $cars->count();
    }

    /** Машина без номеров реестра в контактах: список (его чистит `OwnerContacts::clean`), без списка — прежние поля. */
    public static function clean(Car $car): void
    {
        $raw = (array) ($car->insured_contacts ?? []);
        if ($raw) {
            // Список заново — `OwnerContacts::sync` по нему поставит имя и телефоны; пустой — владельца нет.
            $car->insured_contacts = OwnerContacts::clean($raw) ?: null;
        }
        // Сырые значения: чтение `insured_phone` номер поставщика уже прячет (`Car::getInsuredPhoneAttribute`).
        foreach (['insured_phone', 'insured_phone2'] as $col) {
            if (self::has((string) ($car->getAttributes()[$col] ?? ''))) {
                $car->{$col} = null;
            }
        }
        $car->isDirty() && $car->save();
    }

    /** Прежние поля машины перед записью (`Car::saving`): номер реестра не записывается. */
    public static function shield(Car $car): void
    {
        foreach (['insured_phone', 'insured_phone2'] as $col) {
            if ($car->isDirty($col) && self::has((string) ($car->getAttributes()[$col] ?? ''))) {
                $car->{$col} = null;
            }
        }
    }

    private static function source(Message $m, string $n): string
    {
        foreach ([$m->ownText(), $m->replyText()] as $own) {
            foreach (Patterns::phones(Signature::split($own, $m->from_name)[1]) as $p) {
                if (Phone::normalize($p) === $n) {
                    return self::SIGNATURE;
                }
            }
        }

        return self::EMAIL;
    }

    private static function vendorOf(Message $m): ?int
    {
        $sender = QuotationStripper::forwardedSender($m->text_body) ?? $m->from_email;
        $scope = $m->account?->scope ?? Scope::Offers;

        return Vendor::forSender($sender, $scope)?->id ?? Vendor::forSender($sender, $scope === Scope::Park ? Scope::Offers : Scope::Park)?->id
            ?? $m->thread?->offer?->vendor_id;
    }

    /** Адреса и домены поставщика для письма: отправитель (пересланное — из «От:»), все адреса и домены вендоров. */
    private static function supplierEmails(Message $m, string $body): array
    {
        static $vendors = null, $at = 0;
        if ($vendors === null || time() - $at >= 60) {
            $vendors = Vendor::query()->get(['senders', 'park_senders'])
                ->flatMap(fn ($v) => [...(array) $v->senders, ...(array) $v->park_senders])
                ->map(fn ($s) => mb_strtolower(trim((string) $s)))->filter()->unique()->values()->all();
            $at = time();
        }
        $sender = mb_strtolower((string) (QuotationStripper::forwardedSender($body) ?? $m->from_email));
        $own = array_map('mb_strtolower', Message::ownEmails());
        $list = $vendors;
        if ($sender !== '' && ! in_array($sender, $own, true)) {
            $list[] = $sender;
            $domain = (string) preg_replace('/.*@/u', '', $sender);
            ! in_array($domain, self::PUBLIC_DOMAINS, true) && $list[] = $domain;
        }

        return array_values(array_unique(array_filter($list, fn ($e) => ! in_array($e, self::PUBLIC_DOMAINS, true) && ! str_ends_with($e, 'xcar.ru'))));
    }

    private static function isSupplierEmail(string $email, array $list): bool
    {
        if (in_array($email, Message::ownEmails(), true) || str_ends_with($email, 'xcar.ru')) {
            return false;
        }

        return in_array($email, $list, true) || in_array((string) preg_replace('/.*@/u', '', $email), $list, true);
    }
}

<?php

namespace App\Offers;

use App\Billing\InvoiceState;
use App\Billing\Robot;
use App\Billing\Vat;
use App\Cars\Car;
use App\Cars\Sources\Collect;
use App\Mail\Attachment;
use App\Mail\Extraction\DocumentText;
use App\Mail\Message;
use App\Notifications\DealEventNotice;
use App\Notifications\Notify;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Actions\UpdateOffer;
use App\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * НДС того, у кого забираем машину (20.11.2026, бухгалтер: «по договору комиссии нужно узнавать, по какой системе НДС работает
 * тот, у кого мы забираем машину; без НДС — в счёте без НДС, 22 % — 22 % на всю сумму»). Одна дверь разбора письма и документа
 * и записи в `offers.supplier_vat` (ставку счёта за ТС считает `DealContract::vatRate`).
 *
 * Что пишут на проде (поиск 20.11.2026): Совкомбанк — «Сделка НДС не облагается» в письмах вывоза, в договоре комиссии «НДС не
 * облагается» (назначение платежа — шаблон, не считается с 08.12.2026) или «в т.ч. НДС 22 %»; Альфа — «реквизиты для выставления счёта. Без НДС.» / «C НДС.» (латинская C), её счёт и ДКП
 * «В том числе НДС 22 % — 60 049,18 руб.», а бывает «22 % — 0,00 руб.» — это без НДС; Абсолют — «в т.ч. НДС 34 348,13 руб.
 * (22%)»; ВСК — «НДС не облагается… упрощённой системы». Мимо — заказ-наряды ремонта и наши же счета и акты (наш ИНН в тексте,
 * правки счетов хранения «НДС 5 % = …»).
 *
 * Вписал человек — не перебиваем, кроме свежего «без НДС» от поставщика (`beatsHuman`); свежее письмо или документ перебивает прежний автомат.
 *
 * 07.12.2026 (владелец: «поищи ещё способы определять НДС», «при передаче в сделку всё равно переспрашивать, писать — судя по такому-то
 * источнику»): тип собственника — источник `owner` (`fromOwner`: описание лота Мигторга «Собственник ЮЛ/ФЛ», письмо «принадлежит
 * юрлицу»), слабее письма и документа, сильнее вендора, словами в `supplier_vat_note`. Документ с нашим ИНН больше не пропускается
 * целиком — только где мы покупатель или комиссионер, а не продавец (`ours`): договор комиссии Совкомбанка, где ПРАЙМ комиссионер, и есть их «НДС не
 * облагается» (62 таких по проду выпадали). Переспрос «Принять» показывает, откуда ставка (`hint`).
 */
final class SupplierVat
{
    /** Документ не о продаже машины поставщиком: ремонт, наши счета и акты, хранение. */
    private const SKIP = '/заказ[\s-]*наряд|ремонтн\w*\s+работ|хранени[ея]\s+(?:ТС|транспорт|автомоб)/ui';

    /** Наш ИНН или имя в документе (ПРАЙМ, Р.О.С.). */
    private const US = '/5007110932|9704056013|(?:ООО|Общество\s+с\s+ограниченной\s+ответственностью)\W{0,3}(?:ПРАЙМ|Р\.?\s?О\.?\s?С\b)/ui';

    /** Роль сразу за именем: «…«Прайм», именуемое в дальнейшем «Продавец»» — она и решает. */
    private const NAMED = '/^[^.;]{0,160}?именуем\w*\s+(?:в\s+дальнейшем\s+)?\W{0,2}(?:(Покупател|Комиссионер|Плательщик|Заказчик)|(Продав|Поставщик|Исполнитель))/ui';

    /**
     * Назначение платежа в договоре комиссии Совкомбанка: «Оплата за повреждённое ТС …, по договору комиссии № …. НДС не облагается» —
     * про перевод комиссионеру, а не про НДС собственника (08.12.2026, владелец по 91720/2026, 611446/2026, 687805/2026: подписанный ДКП —
     * «в том числе НДС 22 %»). Ставку оттуда берём, «не облагается» — нет. Открывающей кавычки может не быть: распознанный скан
     * её теряет («указывать: Оплата за …. НДС не облагается»», 21.12.2026, 1010580/2026 — скан сбросил 22 % Андрея, счёт ушёл без НДС).
     */
    private const PURPOSE = '/назначени\w*\s+платежа[^»"”]{0,400}?(?:без\s+НДС|НДС\s+не\s+облага\w*)/ui';

    /** Подпись стороны: покупатель (группа 1) или продавец (группа 2). */
    private const ROLE = '/(Покупател|Комиссионер|Плательщик|Заказчик)|(Продав|Поставщик|Исполнитель)/ui';

    /** Подпись дальше этого (байт) от нашего имени — не о нём. */
    private const ROLE_REACH = 400;

    /**
     * Мы в документе покупатель или комиссионер — он поставщика (договор комиссии Совкомбанка, ДКП и счёт Альфы на Р.О.С.), продавец,
     * поставщик или исполнитель — наш (счёт, ДКП покупателю), роли не видно — тоже пропуск (хранение «НДС 5 %»). Роль —
     * по ближайшей подписи перед нашим именем или ИНН (08.12.2026, ревью: ДКП в две колонки после распознавания — одна строка, «Продавец»
     * Альфы и «Покупатель» Р.О.С. рядом). Хоть одно место продавцом — наш.
     */
    private static function ours(string $t): bool
    {
        if (! preg_match_all(self::US, $t, $us, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        preg_match_all(self::ROLE, $t, $roles, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $buy = false;
        foreach ($us[0] as [$name, $at]) {
            if (preg_match(self::NAMED, mb_strcut($t, $at + strlen($name), 400), $n)) {
                if (isset($n[2]) && $n[2] !== '') {
                    return true;
                }
                $buy = true;

                continue;
            }
            $near = null;
            foreach ($roles as $r) {
                if ($r[0][1] < $at && $at - $r[0][1] <= self::ROLE_REACH) {
                    $near = isset($r[2]) && $r[2][1] >= 0 ? 'sell' : 'buy';
                }
            }
            if ($near === 'sell') {
                return true;
            }
            $buy = $buy || $near === 'buy';
        }

        return ! $buy;
    }

    /** Ставка из текста или null — ничего про НДС не сказано. */
    public static function fromText(string $text): ?int
    {
        $t = (string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
        // Распознанный скан пишет ноль буквой: «НДС 22 % - О,00 (Ноль рублей…)», «1 632 о00,о0» (12.12.2026, доверенность с ДКП по
        // Mazda CX-5 0183/046/01391/26 вышла «22 %», и сделка, оплаченная Альфе напрямую, ушла на Р.О.С.).
        $t = (string) preg_replace('/(?<=\d)[ОOоo]|[ОOоo](?=\d|[,.]\d)/u', '0', $t);
        if ($t === '' || preg_match(self::SKIP, $t) || self::ours($t)) {
            return null;
        }
        $t = (string) preg_replace_callback(self::PURPOSE, fn ($m) => (string) preg_replace('/без\s+НДС|НДС\s+не\s+облага\w*/ui', '', $m[0]), $t);
        $nds = 'НДС';
        $num = '(\d{1,3}(?:[ \x{00A0}]?\d{3})*(?:[.,]\d{1,2})?)';
        // «в т.ч. НДС 22 % — 46 852,46 руб.», «В том числе НДС 22% - 0,00 руб.», «включая НДС 20 %»: ставка, при нулевой сумме — без НДС.
        // Все такие места: хоть одна нулевая сумма («22 % — 0,00 руб.» у Альфы) — без НДС, иначе первая ставка.
        if (preg_match_all('/(?:в\s*т\.?\s*ч\.?|в\s+том\s+числе|включая)\s+'.$nds.'\s*\(?\s*(\d{1,2})\s*%\s*\)?(?:\s*(?:[-–—:=]|в\s+размере)\s*'.$num.')?/ui', $t, $all, PREG_SET_ORDER)) {
            $rate = null;
            foreach ($all as $m) {
                if (isset($m[2]) && $m[2] !== '' && self::amount($m[2]) == 0.0) {
                    return 0;
                }
                $rate ??= self::rate($m[1]);
            }
            if ($rate !== null) {
                return $rate;
            }
        }
        // «в т.ч. НДС 34 348,13 руб. (22%)» (Абсолют).
        if (preg_match('/'.$nds.'\s*[-–—:]?\s*'.$num.'\s*(?:руб\.?|₽|р\.)?\s*\(\s*(\d{1,2})\s*%\s*\)/ui', $t, $m) && ($r = self::rate($m[2])) !== null) {
            return self::amount($m[1]) == 0.0 ? 0 : $r;
        }
        // «УСН» (08.12.2026): ИП и организации на упрощёнке пишут в реквизитах просто «УСН» / «применяет УСН» — без НДС.
        if (preg_match('/без\s+'.$nds.'|'.$nds.'\s+не\s+облага|упрощ[её]нн\w*\s+систем\w*\s+налогооблож/ui', $t)
            || preg_match('/(?<![\p{L}])УСН(?![\p{L}])/u', $t)) {
            return 0;
        }
        // «НДС 20 %», «ставка НДС 22%», «НДС исчисляется по ставке 22%» (договор комиссии Совкомбанка, 1 из 225).
        if (preg_match('/'.$nds.'\s*(?:исчисля\w*\s+)?(?:по\s+ставке\s+)?\(?\s*(\d{1,2})\s*%/ui', $t, $m) && ($r = self::rate($m[1])) !== null) {
            return $r;
        }
        // «C НДС.» (латинская C у Альфы) без ставки — общая ставка 2026 года.
        if (preg_match('/(?<![\p{L}\d])[сcСC]\s+'.$nds.'(?![\p{L}])/u', $t)) {
            return 22;
        }

        return null;
    }

    private static function rate(string $digits): ?int
    {
        $r = (int) $digits;

        return in_array($r, Vat::RATES, true) && $r > 0 ? $r : null;
    }

    private static function amount(string $sum): float
    {
        return (float) str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $sum);
    }

    /** Ставка из письма поставщика: свои слова без цитат (наши счета в цитате — не его НДС). */
    public static function fromLetter(Message $message): ?int
    {
        return $message->isFromVendor() && ! $message->isAutomatic() ? self::fromText($message->ownText()) : null;
    }

    /**
     * Ставка из документов поставщика по машине — самого свежего письма, где она есть (договор комиссии, его счёт или ДКП).
     *
     * @return array{rate: int, at: Carbon, message_id: ?int, snippet: string}|null
     */
    public static function fromDocuments(Car $car): ?array
    {
        $found = null;
        foreach (Collect::files($car) as $file) {
            // Вложение письма поставщика (и пересылки сотрудника — `isFromVendor`) или документ машины, приложенный руками (07.12.2026).
            if ($file instanceof Attachment) {
                if ($file->isPhoto() || ! ($message = $file->message) || ! $message->isFromVendor()) {
                    continue;
                }
                [$at, $messageId] = [$message->date_at ?? $message->created_at, $message->id];
            } elseif ($file instanceof \App\Mail\Scan\Paper) {
                [$at, $messageId] = [$file->media->created_at, null];
            } else {
                continue;
            }
            $text = $file->isImage() ? DocumentText::cached($file) : DocumentText::layer($file);
            if (! $text || ! self::saleDocument($text) || ($rate = self::fromText($text)) === null) {
                continue;
            }
            if (! $found || $at->gt($found['at'])) {
                $flat = (string) preg_replace('/\s+/u', ' ', $text);
                $pos = mb_stripos($flat, 'НДС');
                $found = ['rate' => $rate, 'at' => $at, 'message_id' => $messageId, 'snippet' => $pos === false ? '' : mb_substr($flat, max(0, $pos - 40), 80)];
            }
        }

        return $found;
    }

    /**
     * Документ о продаже самой машины: его счёт («Оплата за повреждённое ТС»), договор комиссии или купли-продажи. Соглашение о
     * страховом возмещении и уведомление об абандоне лизинговой машины несут НДС возмещения и лизинга, а не продавца (прогон по
     * проду 20.11.2026: 2610101663, 2610272958 вышли бы «22 %», хотя Совкомбанк пишет «Сделка НДС не облагается»).
     */
    public static function saleDocument(string $text): bool
    {
        $t = (string) preg_replace('/\s+/u', ' ', $text);

        return (bool) preg_match('/сч[её]т\s+на\s+оплату|оплата\s+за\s+поврежд|договор\w*\s+комисси|договор\w*\s+купли[\s-]*продажи/ui', $t)
            && ! preg_match('/страхов\w+\s+возмещени|абандон/ui', $t);
    }

    /**
     * НДС по типу собственника — подсказка, а не факт (ЮЛ на упрощёнке — без НДС): описание лота Мигторга (`Migtorg::ownerOf`), письмо
     * «принадлежит юрлицу» (`Flag::LegalOwner`). ИП — без вывода: чаще упрощёнка.
     *
     * @return array{rate: int, note: string}|null
     */
    public static function fromOwner(Offer $offer): ?array
    {
        $lot = \Illuminate\Support\Facades\DB::table('migtorg_lots')->where('offer_id', $offer->id)->whereNotNull('data')->orderByDesc('id')->value('data');
        $owner = $lot ? (json_decode($lot, true)['owner'] ?? null) : null;
        if ($owner === 'company' || $owner === 'person') {
            return ['rate' => $owner === 'company' ? 22 : 0, 'note' => 'Описание лота на Мигторге: собственник '.($owner === 'company' ? 'ЮЛ' : 'ФЛ')];
        }
        if (in_array(Flag::LegalOwner->value, (array) ($offer->carRecord()?->flags ?? []), true)) {
            return ['rate' => 22, 'note' => 'Письмо поставщика: собственник юрлицо'];
        }

        return null;
    }

    /** Тип собственника известен — ставка источником `owner`, если сильнее ничего нет (Мигторг, ночной прогон). */
    public static function onOwner(Offer $offer): bool
    {
        try {
            if (! ($found = self::fromOwner($offer))) {
                return false;
            }
            // Идущая сделка: подсказка ставку не меняет (счёт и схема — по письму или руками), кроме пустой → «без НДС» (счёт тот же).
            if ($offer->supplier_vat !== $found['rate'] && ! ($offer->supplier_vat === null && $found['rate'] === 0)
                && Deal::where('offer_id', $offer->id)->active()->exists()) {
                return false;
            }

            return self::put($offer, $found['rate'], 'owner', null, null, note: $found['note']);
        } catch (Throwable $e) {
            Log::warning('НДС поставщика по собственнику не встал', ['offer' => $offer->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Откуда стоит ставка — для переспроса «Принять» (07.12.2026, владелец: «судя по такому-то источнику с НДС, выберите»). Вписанное
     * руками не переспрашиваем — null.
     *
     * @return array{rate: int, text: string}|null
     */
    public static function hint(Offer $offer): ?array
    {
        if ($offer->supplier_vat === null || $offer->supplier_vat_source === 'human') {
            return null;
        }
        $rate = (int) $offer->supplier_vat;
        $word = $rate ? 'с НДС '.Vat::label($rate) : 'без НДС';
        $on = $offer->supplier_vat_at?->format('d.m');
        $text = match ($offer->supplier_vat_source) {
            'owner' => ($offer->supplier_vat_note ?: 'Тип собственника').', значит скорее '.$word,
            'letter' => 'Письмо поставщика'.($on ? ' от '.$on : '').': '.$word,
            'document' => 'Документ поставщика'.($on ? ' от '.$on : '').': '.$word,
            'vendor' => 'Обычно у '.($offer->vendor?->name ?? 'поставщика').' '.$word,
            default => 'В карточке машины '.$word,
        };

        return ['rate' => $rate, 'text' => $text];
    }

    /** Письмо поставщика по машине — его ставка, если сказана (`OnMessage`). */
    public static function onLetter(Offer $offer, Message $message): void
    {
        if (($rate = self::fromLetter($message)) !== null) {
            self::put($offer, $rate, 'letter', $message->id, $message->date_at ?? $message->created_at, self::actor($offer));
        }
    }

    /**
     * Кто правит за живое письмо или документ поставщика в идущей сделке — система (`Robot`): без пользователя схема за НДС не идёт
     * (08.12.2026, владелец: Альфа пишет «C НДС» в письме с реквизитами — сделка должна уйти на Р.О.С.). Без сделки — никто.
     */
    private static function actor(Offer $offer): ?User
    {
        return Deal::where('offer_id', $offer->id)->active()->exists() ? Robot::user() : null;
    }

    /** Документы машины прочитаны — ставка из самого свежего, где она есть (`Collect`). */
    public static function onDocuments(Car $car): void
    {
        try {
            if (($offer = $car->offer) && ($doc = self::fromDocuments($car))) {
                self::put($offer, $doc['rate'], 'document', $doc['message_id'], $doc['at'], self::actor($offer));
            }
        } catch (Throwable $e) {
            Log::warning('НДС поставщика из документов не встал', ['car' => $car->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Записать ставку: вписанную человеком не трогаем, прежний автомат свежее — тоже. Сделка идёт и ставка в договоре не вписана
     * руками — счёт за ТС перевыставляется за ней (`SyncDealInvoices`), админам строкой; оплаченный — громко, разобраться.
     */
    public static function put(Offer $offer, int $rate, string $source, ?int $messageId, ?Carbon $at, ?User $by = null, ?string $note = null): bool
    {
        if (! in_array($rate, Vat::RATES, true) || ($offer->supplier_vat_source === 'human' && ! self::beatsHuman($offer, $rate, $source, $at))
            || ($offer->supplier_vat_at && $at && $at->lt($offer->supplier_vat_at) && in_array($offer->supplier_vat_source, ['letter', 'document'], true))
            // Тип собственника — слабее письма и документа.
            || ($source === 'owner' && in_array($offer->supplier_vat_source, ['letter', 'document'], true))) {
            return false;
        }
        if ($offer->supplier_vat === $rate && $offer->supplier_vat_source === $source && $offer->supplier_vat_note === $note) {
            return false;
        }
        $was = $offer->supplier_vat;
        // Схема сделки идёт за ставкой (`SchemeFollowsVat`) только при пользователе: его дают живые письмо и документ (`onLetter`,
        // `onDocuments` — `actor`), ночной прогон и подсказка собственника — нет.
        app(UpdateOffer::class)($offer, ['supplier_vat' => $rate, 'supplier_vat_source' => $source, 'supplier_vat_message_id' => $messageId, 'supplier_vat_at' => $at ?? now(), 'supplier_vat_note' => $note],
            $by, ['why' => 'НДС поставщика '.self::fromWord($source)]);
        // Пустой НДС и «без НДС» — одна ставка счёта (`DealContract::vatRate`): перевыставлять и будить сотрудников незачем.
        if ($was === $rate || ($was === null && $rate === 0)) {
            return true;
        }
        $deal = Deal::where('offer_id', $offer->id)->active()->latest('id')->first();
        if ($deal && $deal->contract && $deal->contract->vat_rate === null && $deal->isPrime()) {
            $deal->unsetRelation('offer');
            $paid = $deal->issuedInvoices()->where('kind', \App\Billing\ChargeKind::Sale)->where('state', InvoiceState::Paid)
                ->where('vat_rate', '!=', $rate ?: null)->exists();
            if (! $paid) {
                app(SyncDealInvoices::class)($deal->fresh(), $by ?? Robot::user());
            }
            $what = 'НДС поставщика '.Vat::label($rate).' '.self::fromWord($source)
                .($paid ? ', а счёт за ТС уже оплачен с другим НДС, нужно разобраться' : ', счёт за ТС по нему');
            Notify::toDeals(DealEventNotice::supplierVat($deal, $what, $paid));
        }

        return true;
    }

    /**
     * Слово поставщика «без НДС» сильнее выбора человека, если сказано позже (12.12.2026, владелец по ГАЗ 2824NE 8192/046/06667/26:
     * при принятии выбрали «С НДС» против подсказки Мигторга, Альфа написала «Счет будет без НДС. Точно на РОС?» и выставила счёт
     * покупателю без НДС, а сделка так и стояла через Р.О.С.; «система должна сама менять схему»). Наоборот — нет: напрямую Альфе
     * с НДС бывает, это норма (владелец), ручной «без НДС» письмо «С НДС» не перебивает.
     */
    private static function beatsHuman(Offer $offer, int $rate, string $source, ?Carbon $at): bool
    {
        // Реквизиты поставщику выбрали (`ChooseRequisites`) — ставка человека железная.
        if (Deal::where('offer_id', $offer->id)->active()->whereNotNull('scheme_fixed_at')->exists()) {
            return false;
        }

        return $rate === 0 && (int) $offer->supplier_vat > 0 && in_array($source, ['letter', 'document'], true)
            && $at !== null && (! $offer->supplier_vat_at || $at->gt($offer->supplier_vat_at));
    }

    /** «по письму» / «по документу» / «по собственнику» — в «Историю» и уведомление. */
    public static function fromWord(?string $source): string
    {
        return match ($source) { 'letter' => 'по письму', 'document' => 'по документу', 'owner' => 'по собственнику', 'vendor' => 'как у вендора', default => '' };
    }
}

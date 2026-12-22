<?php

namespace App\Offers;

use App\Billing\WorkDays;
use App\Mail\Message;
use App\Media\ForManagers;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Счёт поставщика менеджеру (10.11.2026, владелец по 0790/046/11079/26: «прислали счёт, а как его показать менеджеру —
 * непонятно»). Альфа выставила счёт на покупателя Дениса Трофимова PDF-файлом «2026110917401420261109173917», письмо легло в
 * «Разобрать ответ», а кнопка «Счёт от поставщика получен» перевела сделку на «Оплатить страховой» — менеджер платить должен,
 * а счёта не видит. Где менеджер платит поставщику сам (`Deal::paysSupplierOn` этапа, куда ведёт выход), выход сотрудника
 * туда без счёта не проходит: счёт выбирают файлом (из письма, документов или новым), он открывается менеджеру и
 * называется «Счёт поставщика от …» (`mark`). На этапе оплаты без показанного счёта в CRM — красная строка с «Показать счёт».
 */
final class SupplierInvoice
{
    public const PROP = 'supplier_invoice';

    /** Счёт на прежнего покупателя (имя), сменился покупатель (01.12.2026): не «счёт сделки», менеджеру скрыт. */
    public const STALE = 'buyer_changed';

    /** Выход сотрудника ведёт на оплату поставщику менеджером — без счёта поставщика его не пройти. */
    public static function needs(?Deal $deal, ?Outcome $exit): bool
    {
        return $deal !== null && $exit !== null && $exit->actor === Actor::Staff && $deal->buyer_id && $deal->paysSupplierOn($exit->to);
    }

    /** Этап, на котором менеджер платит поставщику по его счёту. */
    public static function onPay(?Deal $deal, ?Stage $stage): bool
    {
        return $deal !== null && $deal->buyer_id && $deal->paysSupplierOn($stage);
    }

    /**
     * Сделка уже на оплате поставщику менеджером, а счёт ему не показан (10.12.2026: шаг «Письмо с реквизитами» проходит сам по
     * письму Альфы со счётом — `OnInsurerReply::invoiceArrived`), а на разборе письмо со счётом: «Показать» отдаёт его файлы счётом.
     */
    public static function awaited(?Deal $deal, Collection $letters): bool
    {
        return self::invoiceLetters($letters)->isNotEmpty() && $deal !== null && $deal->isActive()
            && self::onPay($deal, $deal->offer?->position(\App\Workflow\Track::Sale)?->stage) && self::shown($deal->offer)->isEmpty();
    }

    /** Письма со счётом (`SupplierLetters::isInvoice`): счётом поставщика становятся только их файлы, не ДКП и не фото из соседних писем. */
    public static function invoiceLetters(Collection $letters): Collection
    {
        return $letters->filter(fn ($m) => $m && SupplierLetters::isInvoice($m))->values();
    }

    /** Показанные менеджеру счета поставщика, новые сверху. */
    public static function shown(Offer $offer): Collection
    {
        return $offer->getMedia('papers')->filter(fn (Media $m) => $m->getCustomProperty(self::PROP) && ForManagers::is($m) && ! $m->getCustomProperty(self::STALE))->sortByDesc('id')->values();
    }

    /** Последний счёт на прежнего покупателя — строкой «на прежнего покупателя» в CRM, пока нового нет. */
    public static function stale(Offer $offer): ?Media
    {
        return $offer->getMedia('papers')->filter(fn (Media $m) => $m->getCustomProperty(self::PROP) && $m->getCustomProperty(self::STALE))->sortByDesc('id')->first();
    }

    /**
     * Сменился покупатель, на которого поставщик выставляет счёт (01.12.2026, владелец по 7925/046/01102/26: Альфа выставила на
     * прежние реквизиты, клиент попросил на другого): показанные счета — на прежнего, менеджеру их больше нет, оплата их не ждёт;
     * новый счёт поставщик выставит по новым реквизитам, его показывают тем же «Показать счёт менеджеру». @return list<string> даты
     */
    public static function retire(Offer $offer, string $was): array
    {
        return self::shown($offer)->map(function (Media $m) use ($was) {
            $m->setCustomProperty(self::STALE, $was)->setCustomProperty('managers', false)->save();

            return $m->created_at->timezone('Europe/Moscow')->format('d.m');
        })->all();
    }

    private const NUMBERS = ['одного' => 1, 'двух' => 2, 'трех' => 3, 'четырех' => 4, 'пяти' => 5, 'шести' => 6, 'семи' => 7, 'восьми' => 8,
        'девяти' => 9, 'десяти' => 10, 'пятнадцати' => 15, 'двадцати' => 20, 'тридцати' => 30];

    /**
     * До какого дня поставщик ждёт оплату по показанному счёту (22.12.2026, VW Polo 0328/046/01192/26: Альфа 14.12 написала «оплату
     * необходимо произвести в течении пяти рабочих дней», а наши часы шага — 14 дней (27.10.2026, владелец), и восемь дней никто не
     * напомнил). Наш срок не трогаем, это срок поставщика рядом с ним: из текста письма, что принесло счёт, от его даты. В письме срока
     * нет, счёт добавлен файлом, сделка не на оплате поставщику — null, сами ничего не придумываем. Праздники не учитываем (`WorkDays`).
     */
    public static function payUntil(?Deal $deal): ?Carbon
    {
        $offer = $deal?->offer;
        if (! $offer || ! $deal->isActive() || ! self::onPay($deal, $offer->position(\App\Workflow\Track::Sale)?->stage)) {
            return null;
        }
        $letter = self::shown($offer)->first()?->getCustomProperty('letter');
        $message = $letter ? Message::find($letter) : null;
        // Сначала свои слова письма; нет — письмо целиком с цитатой: перевыставленный счёт Альфа шлёт без текста (0760/046/15657/26,
        // 11.12.2026), а «пять рабочих дней» стоит в цитате её первого письма. Условие то же, отсчёт — от нового счёта.
        $term = $message?->date_at ? self::term($message->replyText()) ?? self::term((string) $message->text_body) : null;
        if (! $term) {
            return null;
        }

        return ($term[1] ? WorkDays::add($message->date_at->copy(), $term[0]) : $message->date_at->copy()->addDays($term[0]))->endOfDay();
    }

    /** «Оплату необходимо произвести в течении пяти рабочих дней» → [5, рабочие]. @return array{0: int, 1: bool}|null */
    public static function term(string $text): ?array
    {
        $text = str_replace(['ё', '*'], ['е', ''], preg_replace('/\s+/u', ' ', mb_strtolower($text)));
        if (! preg_match('/оплат\w*[^.!?]{0,60}?в течени[еи] (\d{1,2}|[а-я]+)(?: ?\([^)]*\))? ?(рабочих|банковских|календарных)? ?дн/u', $text, $m)) {
            return null;
        }
        $days = ctype_digit($m[1]) ? (int) $m[1] : (self::NUMBERS[$m[1]] ?? 0);

        return $days > 0 ? [$days, in_array($m[2] ?? '', ['рабочих', 'банковских'], true)] : null;
    }

    /** Срок поставщика вышел (день срока ещё не «вышел»). */
    public static function late(?Carbon $until): bool
    {
        return $until !== null && $until->isPast();
    }

    /** Из чего выбрать: документы (PDF и файлы из писем, без кадров лота), из писем — первыми, новые сверху. */
    public static function candidates(Offer $offer): Collection
    {
        return $offer->getMedia('papers')
            ->filter(fn (Media $m) => $m->getCustomProperty('letter') || $m->mime_type === 'application/pdf')
            ->sortBy([fn (Media $a, Media $b) => (int) (bool) $b->getCustomProperty('letter') <=> (int) (bool) $a->getCustomProperty('letter'), fn (Media $a, Media $b) => $b->id <=> $a->id])
            ->values();
    }

    /** Что отметить заранее: последний PDF из письма поставщика (Альфа шлёт счёт одним PDF), иначе ничего. */
    public static function guess(Collection $files): ?Media
    {
        return $files->first(fn (Media $m) => $m->getCustomProperty('letter') && $m->mime_type === 'application/pdf');
    }

    /** Открыть менеджеру как счёт: имя «Счёт поставщика от 09.11.2026» вместо номера со сканера. */
    public static function mark(Media $m, bool $managers = true): void
    {
        $m->name = 'Счёт поставщика от '.$m->created_at->timezone('Europe/Moscow')->format('d.m.Y');
        $m->forgetCustomProperty(self::STALE);
        $m->setCustomProperty(self::PROP, true);
        // Платим поставщику мы («Через Р.О.С.», ПРАЙМ; `TakeSupplierInvoice`, 01.12.2026) — счёт наш, менеджеру его не показываем.
        if (! $managers) {
            $m->save();

            return;
        }
        // Когда показали (16.11.2026): строка шага «Счёт поставщика показан менеджеру» — со временем.
        $m->setCustomProperty('managers', true)->setCustomProperty('shown_at', $m->getCustomProperty('shown_at') ?? now()->toIso8601String())->save();
    }

    /** Счёт поставщика сделки для CRM — показанный менеджеру или наш (платим мы, `mark` без показа), новые сверху. */
    public static function current(Offer $offer): Collection
    {
        return $offer->getMedia('papers')->filter(fn (Media $m) => $m->getCustomProperty(self::PROP) && ! $m->getCustomProperty(self::STALE))->sortByDesc('id')->values();
    }

    /** Подпись строки выбора: «из письма 09.11», «загружен 09.11». */
    public static function origin(Media $m): string
    {
        return ($m->getCustomProperty('letter') ? 'из письма ' : 'добавлен ').$m->created_at->timezone('Europe/Moscow')->format('d.m');
    }
}

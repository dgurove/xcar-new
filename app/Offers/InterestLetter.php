<?php

namespace App\Offers;

use App\Mail\AddressKind;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\SendState;
use App\Mail\Template;
use App\Support\Ago;
use App\Vendors\Vendor;
use App\Workflow\Position;
use Illuminate\Support\Carbon;

/**
 * Письмо о покупке («Выражаем интерес в покупке …», шаблон «Поставщику: уведомление о покупке») — один раз на машину
 * (07.12.2026, начальник: «второй раз пишем Альфе — она воспринимает это как подтверждение, не должно быть такой возможности»).
 *
 * Ушло ли — по нашим письмам в ветках машины, чьи слова начинаются с первой фразы шаблона («Выражаем интерес»): и засчитанные
 * шагу (`supplier_letter` с этим шаблоном — но шагу засчитывается и чужое письмо, поэтому слова сверяются и там), и старые без
 * события; письмо шага с доп. просьбой (`ExtraWant::stageLetter`) начинается так же. Цитата ниже в счёт не идёт.
 *
 * Не нужно вовсе, если до сделки мы уже переписывались с поставщиком по машине (`talked`, тот же день, Z691/046/18227/25: сами
 * просили фото и ПТС, договорились об осмотре, а после «Принять» ушло «Выражаем интерес… за 419 000 ₽» — Альфа выставила счёт;
 * владелец: «надо было сразу менеджера спрашивать»). Письма после начала сделки (доп. запрос на шаге) — не та переписка: тогда
 * письмо о покупке нужно (30.11.2026, Beiben Z691/046/08214/26).
 *
 * Где держит: шаг «Письмо о покупке» засчитывает ушедшее при любом входе (`MarkSupplierLetter::already`), без письма и с перепиской
 * — `letter_skip`, ход наш, «Спросить менеджера» (`MarkSupplierLetter::skipTalked`, `Position::letterStatus` `talked`); отправка из
 * окна письма с этим шаблоном или такими словами — ошибкой (`MailController::send`, `blockError`), пилюли шаблона нет; «Дублирую»
 * у шага нет (`SupplierNudge::STAGES`).
 */
final class InterestLetter
{
    public const NAME = 'Поставщику: уведомление о покупке';

    /** Начало, если шаблона нет. */
    private const OPENING = 'Выражаем интерес';

    /** Id шаблона — на запрос (`once`): воркер Octane живёт дольше, а шаблон могут пересоздать в настройках почты. */
    public static function templateId(): ?int
    {
        return once(fn () => ($id = Template::where('name', self::NAME)->value('id')) ? (int) $id : null);
    }

    public static function isTemplate(mixed $id): bool
    {
        return ctype_digit((string) $id) && (int) $id > 0 && (int) $id === self::templateId();
    }

    /** Первая фраза шаблона до подстановки: «Выражаем интерес в покупке». */
    public static function opening(): string
    {
        return once(function () {
            $head = trim(explode('{{', self::words((string) Template::where('name', self::NAME)->value('body')))[0]);

            return mb_strlen($head) >= 10 ? $head : self::OPENING;
        });
    }

    /** Текст письма начинается с письма о покупке. */
    public static function looksLike(?string $text): bool
    {
        $words = mb_strtolower(self::words((string) $text));

        return $words !== '' && (str_starts_with($words, mb_strtolower(self::opening())) || str_starts_with($words, mb_strtolower(self::OPENING)));
    }

    /** Наше письмо о покупке по машине — самое первое; не ушедшее (сбой) не в счёт. */
    public static function sent(Offer $offer): ?Message
    {
        $columns = ['id', 'thread_id', 'text_body', 'html_body', 'sent_at', 'date_at', 'created_at', 'send_state', 'direction'];
        $fits = fn (Message $m) => self::looksLike($m->text_body ?: $m->html_body);
        if ($id = self::templateId()) {
            $ids = OfferEvent::where('offer_id', $offer->id)->where('type', OfferEventType::SupplierLetter->value)
                ->where('payload->template_id', $id)->get(['payload'])->map(fn (OfferEvent $e) => $e->payload['letter'] ?? null)->filter();
            if ($ids->isNotEmpty() && ($m = self::ours()->whereKey($ids->all())->oldest('id')->get($columns)->first($fits))) {
                return $m;
            }
        }

        return self::ours()->whereHas('thread', fn ($q) => $q->where('offer_id', $offer->id))->oldest('id')->get($columns)->first($fits);
    }

    /**
     * Переписка с поставщиком до сделки — первое наше письмо ему по машине раньше начала идущей сделки; сделки нет — null.
     * Только письма на его адреса (`toSupplier`): пересылка менеджеру или коллеге, письмо площадке торгов — не переписка.
     */
    public static function talked(Offer $offer): ?Message
    {
        $deal = $offer->relationLoaded('deal') ? $offer->deal : $offer->deal()->first();
        if (! $deal?->isActive() || ! $deal->created_at) {
            return null;
        }

        return self::ours()->whereHas('thread', fn ($q) => $q->where('offer_id', $offer->id))
            ->whereRaw('coalesce(sent_at, date_at, created_at) < ?', [$deal->created_at])
            ->with('addresses')->oldest('id')->get()
            ->first(fn (Message $m) => ! self::looksLike($m->text_body ?: $m->html_body) && self::toSupplier($m, $offer));
    }

    /** Письмо адресовано поставщику машины: среди «Кому» и «Копии» — его адрес или адрес его домена. */
    public static function toSupplier(Message $message, Offer $offer): bool
    {
        $offer->loadMissing('vendor.contacts');
        $known = collect([SupplierAddress::to($offer), $offer->contact_email, ...SupplierAddress::cc($offer),
            ...($offer->vendor?->contacts->pluck('email')->all() ?? [])])->filter()->map(fn ($e) => mb_strtolower(trim((string) $e)));
        $domains = $known->map(fn ($e) => (string) preg_replace('/.*@/u', '', $e))->reject(fn ($d) => $d === '' || str_ends_with($d, 'xcar.ru'));
        $own = Message::ownEmails();

        return $message->addresses->whereIn('kind', [AddressKind::To->value, AddressKind::Cc->value])
            ->map(fn ($a) => mb_strtolower(trim((string) $a->email)))
            ->reject(fn ($e) => $e === '' || in_array($e, $own, true) || str_ends_with($e, '@xcar.ru'))
            ->contains(fn ($e) => $known->contains($e) || $domains->contains((string) preg_replace('/.*@/u', '', $e))
                || ($offer->vendor_id && Vendor::forSender($e, Scope::Offers)?->id === $offer->vendor_id));
    }

    /**
     * Ошибка для окна письма: письмо о покупке уже уходило — второе не шлём; переписка с поставщиком была до сделки — оно не нужно,
     * сначала спросить менеджера. Иначе null.
     */
    public static function blockError(Offer $offer): ?string
    {
        if ($sent = self::sent($offer)) {
            return 'Письмо о покупке по этой машине уже уходило'.self::on($sent).'. Второй раз нельзя: поставщик примет его за подтверждение';
        }
        if ($talk = self::talked($offer)) {
            return 'Переписка с поставщиком по машине уже была'.self::on($talk).': письмо о покупке не нужно, сначала спросить менеджера';
        }

        return null;
    }

    /** Первое письмо переписки, из-за которой шаг не просит письма о покупке (`letter_skip` позиции), — для строки шага. */
    public static function skipped(Position $position): ?array
    {
        $skip = $position->payload['letter_skip'] ?? null;

        return $skip ? ['id' => $skip['id'] ?? null, 'at' => ! empty($skip['at']) ? Carbon::parse($skip['at']) : null] : null;
    }

    /** Наши ушедшие письма (сбой отправки — не в счёт). */
    private static function ours()
    {
        return Message::where('direction', Direction::Out->value)
            ->where(fn ($q) => $q->whereNull('send_state')->orWhere('send_state', '!=', SendState::Failed->value));
    }

    private static function on(Message $m): string
    {
        $at = $m->sent_at ?? $m->date_at ?? $m->created_at;

        return $at ? ' '.Ago::day($at) : '';
    }

    /** Слова письма без разметки и приветствия, пробелы схлопнуты. */
    private static function words(string $text): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(br|/div|/p)\b[^>]*>#i', "\n", $text)), ENT_QUOTES | ENT_HTML5);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return trim((string) preg_replace('/^(?:здравствуйте|добрый (?:день|вечер)|доброе утро)[!.,]*\s*/ui', '', $text));
    }
}

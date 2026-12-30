<?php

namespace App\Mail;

use App\Mail\Extraction\Intent;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Park\City;
use App\Support\StaffCache;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Письма, которые никто не разобрал, — одна дверь тревоги (30.12.2026, владелец: «ни в коем случае не должно быть такого, что письмо
 * тихо прячется», «даже если система не знает эту страховую, должно кричать»; УАЗ Интери Л4684622 и Dongfeng ВСК 11730736 лежали молча).
 * Правило обратное: кричит любое входящее, пока у него нет ТС или решения человека, — узнавать страховую не нужно. Считается по базе,
 * а не событиями: упавший разбор письма тревогу не гасит. Видит только владелец (`sees`). Отсюда берут шапка, окно
 * (`x-mail.unhandled`), пуш и Telegram (`Actions\UnhandledAlarm`).
 *
 * Гаснет: письмо легло к ТС; «Не про ТС» (`Actions\SettleThread`) — пока в переписке не появится новый номер убытка, VIN или госномер;
 * «Не заявка» у цепочки — то же решение. Архив, «Прочитано» и ответ не гасят.
 */
final class Unhandled
{
    /** Первые минуты письмо тихое: система успевает завести ТС сама. */
    public const GRACE = 5;

    /** Столько минут без решения — окно поверх всего, которое не закрыть. */
    public const LOUD = 120;

    /** Ящик молчит столько минут — о нём тоже кричим. */
    public const BOX = 15;

    /** Запуск: чужие номера в письмах по заведённым ТС и непринятые письма — только с этого дня. */
    public const SINCE = '2026-12-29';

    /** Письмо пришло в ящик давно, а записано сейчас (дочитка истории) — не новое. */
    private const HISTORY_DAYS = 30;

    /** Что решают прямо в окне: только оно и запирает экран. Сбой ящика владелец из окна не починит. */
    private const LOCKS = ['letter', 'chain', 'foreign', 'draft'];

    public static function sees(?User $user): bool
    {
        return (bool) $user?->isOwner();
    }

    /**
     * Список для шапки и окна: на полминуты или до события почты.
     *
     * @return list<array{kind: string, id: int, at: int}>
     */
    public static function items(?User $user): array
    {
        return self::sees($user) ? StaffCache::remember('mail-unhandled', 30, fn () => self::collect(), StaffCache::COUNTS) : [];
    }

    /** @param list<array{kind: string, id: int, at: int}> $items */
    public static function locked(array $items): bool
    {
        $edge = now()->subMinutes(self::LOUD)->getTimestamp();

        return (bool) array_filter($items, fn (array $i) => in_array($i['kind'], self::LOCKS, true) && $i['at'] <= $edge);
    }

    /** Окно: `none` — нечего, `free` — открывается из шапки, `locked` — открыто само и не закрывается. */
    public static function state(array $items): string
    {
        return ! $items ? 'none' : (self::locked($items) ? 'locked' : 'free');
    }

    /**
     * Экран, где письмо как раз разбирают: почта, «Из писем», новая заявка, черновик из письма или «Неразобранное», ящики. Окно туда не
     * лезет; ушёл с него — вернётся.
     */
    public static function here(Request $request): bool
    {
        if ($request->is('letters', 'work/mail', 'work/mail/*', 'mail', 'mail/*', 'offers/from-mail', 'offers/from-mail/*', 'requests/from-mail', 'requests/from-mail/*', 'requests/new', 'settings/mailboxes', 'settings/mailboxes/*')) {
            return true;
        }
        $offer = $request->route('offer');

        return $offer instanceof Offer && ($offer->unsorted_at !== null || ($request->hasSession() && $request->session()->has("mail-draft.{$offer->id}")));
    }

    /** Отпечаток состава: сменился — открытый список перечитывается. */
    public static function print(array $items): string
    {
        return substr(md5(implode(',', array_map(fn (array $i) => $i['kind'].$i['id'], $items))), 0, 12);
    }

    /** @return list<array{kind: string, id: int, at: int}> старые сверху */
    public static function collect(): array
    {
        return City::unscoped(function () {
            $items = [...self::letters(), ...self::chains(), ...self::foreign(), ...self::stuck(), ...self::drafts(), ...self::boxes()];
            usort($items, fn (array $a, array $b) => [$a['at'], $a['id']] <=> [$b['at'], $b['id']]);

            return $items;
        });
    }

    /** Ветки без ТС и без решения. */
    private static function letters(): array
    {
        $threads = Thread::query()->whereNull('offer_id')->whereNull('vehicle_id')
            ->whereHas('messages', fn ($m) => $m->where('direction', Direction::In)->where('created_at', '<=', now()->subMinutes(self::GRACE)))
            ->where(fn ($w) => $w->whereNull('settled_at')
                ->orWhere(fn ($s) => $s->whereNull('settled_by')->whereHas('messages', fn ($m) => $m->where('direction', Direction::In)->whereColumn('mail_messages.created_at', '>', 'mail_threads.settled_at')))
                ->orWhereRaw("not (mail_threads.keys <@ coalesce(mail_threads.settled_keys, '[]'::jsonb))"))
            ->get(['id', 'settled_at', 'settled_by', 'settled_keys']);
        $messages = self::incoming()->whereIn('thread_id', $threads->pluck('id'))->get()->groupBy('thread_id');
        $out = [];
        foreach ($threads as $thread) {
            $at = $messages->get($thread->id, collect())->filter(fn (Message $m) => ! self::ofMailService($m) && self::news($thread, $m))->min('created_at');
            if ($at) {
                $out[] = ['kind' => 'letter', 'id' => $thread->id, 'at' => $at->getTimestamp()];
            }
        }

        return $out;
    }

    /** Письмо ещё не решено: решения нет, после отметки запуска пришло новое, в решённой переписке — новый номер. */
    private static function news(Thread $thread, Message $m): bool
    {
        return ! $thread->settled_at
            || (! $thread->settled_by && $m->created_at->gt($thread->settled_at))
            || array_diff($m->keys(), $thread->settled_keys ?? []) !== [];
    }

    /**
     * Цепочка «Из писем» ждёт, а её ветки уже у другой ТС («выдать ТС А и Б»: письма легли к А, Б никто не завёл). Цепочку той же ТС
     * привязывают часы парковки (`RegisterCandidate::sweep`).
     */
    private static function chains(): array
    {
        return self::rows('chain', Candidate::where('state', CandidateState::New)->where('created_at', '<=', now()->subMinutes(self::GRACE))
            ->whereHas('messages')
            ->whereDoesntHave('messages', fn ($m) => $m->whereHas('thread', fn ($t) => $t->whereNull('offer_id')->whereNull('vehicle_id')))
            ->get(['id', 'created_at']), 'created_at');
    }

    /**
     * Письмо легло к ТС, а номера убытка или VIN из него в CRM нет: новая ТС внутри старой переписки. Другой год того же номера и
     * опечатка в VIN (до двух знаков) — та же ТС.
     */
    private static function foreign(): array
    {
        $rows = DB::select(<<<'SQL'
            select m.id, m.created_at, k.key, c.vin, t.settled_keys
            from mail_messages m
            join mail_threads t on t.id = m.thread_id
            left join offers o on o.id = t.offer_id
            left join park_vehicles v on v.id = t.vehicle_id
            left join cars c on c.id = coalesce(o.car_id, v.car_id)
            join mail_message_keys k on k.message_id = m.id
            where m.direction = 'in' and m.created_at >= ? and m.created_at <= ? and (t.offer_id is not null or t.vehicle_id is not null)
              and ((k.key like 'code:%' and not exists (select 1 from cars x where x.claim_ref_key = substr(k.key, 6)))
                or (k.key like 'vin:%' and not exists (select 1 from cars x where x.vin = substr(k.key, 5))))
            order by m.id
            SQL, [max(self::SINCE, now()->subDays(self::HISTORY_DAYS)->toDateString()), now()->subMinutes(self::GRACE)]);
        $out = [];
        foreach ($rows as $row) {
            [$kind, $value] = explode(':', $row->key, 2);
            $same = $kind === 'vin'
                ? $row->vin && strlen($value) === strlen((string) $row->vin) && levenshtein($value, strtoupper($row->vin)) <= 2
                : preg_match('/^(\d{4,7})20\d{2}$/', $value, $m) && DB::table('cars')->whereRaw('claim_ref_key ~ ?', ['^'.$m[1].'20[0-9]{2}$'])->exists();
            if (! $same && ! in_array($row->key, json_decode($row->settled_keys ?? '[]', true) ?: [], true)) {
                $out[$row->id] ??= ['kind' => 'foreign', 'id' => (int) $row->id, 'at' => Carbon::parse($row->created_at)->getTimestamp()];
            }
        }

        return array_values($out);
    }

    /** Письмо записано, но не прочитано или следствия не прошли; своей строкой — только если его ветка ещё не в списке. */
    private static function stuck(): array
    {
        return self::rows('stuck', Message::where('direction', Direction::In)->where('created_at', '>=', self::SINCE)->where('created_at', '<=', now()->subMinutes(10))
            ->where(fn ($w) => $w->whereNull('handled_at')->orWhere('parse_state', '!=', ParseState::Parsed))
            ->where(fn ($w) => $w->whereNull('thread_id')->orWhereHas('thread', fn ($t) => $t->whereNotNull('offer_id')->orWhereNotNull('vehicle_id')))->get(['id', 'created_at']), 'created_at');
    }

    /** Черновики «Неразобранное» дольше нормы (`Tasks\Sources\Unsorted`, 2 часа). */
    private static function drafts(): array
    {
        return self::rows('draft', Offer::where('state', OfferState::Draft)->where('unsorted_at', '<=', now()->subMinutes(self::LOUD))->get(['id', 'unsorted_at']), 'unsorted_at');
    }

    /** Ящик давно не обновлялся; в «Спаме» пачка писем, которую не перенесли сами (`SpamRescue`). */
    private static function boxes(): array
    {
        $accounts = Account::where('is_active', true)->get(['id', 'synced_at', 'created_at']);
        $quiet = $accounts->filter(fn (Account $a) => ($a->synced_at ?? $a->created_at)?->lt(now()->subMinutes(self::BOX)))
            ->map(fn (Account $a) => ['kind' => 'box', 'id' => $a->id, 'at' => ($a->synced_at ?? $a->created_at)->getTimestamp()]);
        $spam = $accounts->map(fn (Account $a) => ($wave = SpamRescue::wave($a->id)) ? ['kind' => 'spam', 'id' => $a->id, 'at' => $wave['at']] : null)->filter();

        return [...$quiet->values()->all(), ...$spam->values()->all()];
    }

    private static function rows(string $kind, Collection $rows, string $at): array
    {
        return $rows->map(fn ($r) => ['kind' => $kind, 'id' => $r->id, 'at' => $r->{$at}->getTimestamp()])->values()->all();
    }

    /** Входящие, пришедшие сейчас, а не историей ящика. */
    private static function incoming()
    {
        return Message::where('direction', Direction::In)
            ->where('created_at', '<=', now()->subMinutes(self::GRACE))
            ->whereRaw("coalesce(internal_at, created_at) > created_at - interval '".self::HISTORY_DAYS." days'")
            ->select(['id', 'thread_id', 'account_id', 'direction', 'subject', 'from_email', 'attachments_count', 'parsed', 'created_at']);
    }

    /**
     * Письмо самой почты: отказ сервера, вход в аккаунт, новости VK WorkSpace. Только такое молчит без решения, и то если в нём нет
     * номера, VIN, госномера и вложений.
     */
    public static function ofMailService(Message $message): bool
    {
        return ! $message->keys() && ! $message->attachments_count && Intent::mailService($message->from_email);
    }
}

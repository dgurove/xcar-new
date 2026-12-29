<?php

namespace App\Offers;

use App\Notifications\TakeApprovalDecidedNotice;
use App\Notifications\TakeApprovalNotice;
use App\Telegram\Retract;
use App\Users\Role;
use App\Users\User;
use App\Workflow\Actions\TakeForManager;
use App\Workflow\Events\StageEntered;
use App\Workflow\Outcome;
use App\Workflow\Track;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Беру в работу» за менеджера от модератора — с согласованием админа (07.12.2026, владелец: «Алина хочет нажимать „Беру в работу“
 * за менеджера, но тогда пусть у Андрея спрашивает, согласует ли он; как-то надо сделать, чтобы Андрей как можно скорее ответил»).
 *
 * - Модератор (`! User::takesForManager`) жмёт «Беру в работу» за менеджера, «Уже согласился» или «Берёт» доп. просьбы — шторка
 *   «Согласовать с Андреем» (`x-route.take-approval-sheet`, комментарий необязателен), просьба — `TakeApproval`, одна на сделку.
 *   Сделка стоит. В шаге — «Ждём согласования» (`x-route.path`), админу «Согласовать» / «Не согласовать», модератору «Отозвать».
 * - Кому пишем — строка «Ответственных» `Responsibility::TAKE_APPROVER` (Андрей), никого — всем админам (`pinged`): Telegram с
 *   кнопками «Согласовать» / «Не согласовать» (`UpdateHandler::approve`, одно нажатие) и пуш, что ждёт нажатия. Согласовать может
 *   любой админ — кто первый. Молчат — каждые 15 минут прежнее сообщение снимается и уходит заново внизу чата (`sweep`), ночью
 *   (22–8 по Москве) не будим.
 * - Согласовали — тот же «Беру в работу» за менеджера от имени модератора (`TakeForManager`), в «Истории» — кто согласовал;
 *   модератору — ответ уведомлением. Не нужна (менеджер ответил сам, шаг сменился, сделка ушла) — гаснет `void` (`sweep`, `stale`).
 * - Исключение — менеджер с `users.staff_takes` (Сахиб): модератор жмёт сразу, с «Вы уверены?» (`Warnings::takeFor`).
 */
final class TakeApprovals
{
    /** Повтор, пока не ответили. */
    public const EVERY = 15;

    /** Ночью не будим: с 22 до 8 по Москве. */
    private const QUIET_FROM = 22;

    private const QUIET_TO = 8;

    public static function open(?Deal $deal): ?TakeApproval
    {
        return $deal?->id ? TakeApproval::open()->where('deal_id', $deal->id)->with(['asker', 'exit', 'deal.buyer'])->first() : null;
    }

    /** Кто может согласовать — админы. */
    public static function approvers(): Collection
    {
        return User::withRole(Role::Admin)->whereNull('rejected_at')->where('is_demo', false)->get();
    }

    /** Кому пишем — «Согласует «Беру в работу» за менеджера» в «Ответственных», никого — всем админам. */
    public static function pinged(): Collection
    {
        $ids = TabOwner::query()->where('preset', Responsibility::TAKE_APPROVER)->pluck('user_id')->all();
        $admins = self::approvers();
        $chosen = $admins->whereIn('id', $ids)->values();

        return $chosen->isNotEmpty() ? $chosen : $admins;
    }

    /** Имя того, у кого спрашиваем, для шторки и шага: «Андрей» (несколько или никого — «админа»). */
    public static function whom(): string
    {
        $pinged = self::pinged();

        return $pinged->count() === 1 ? $pinged->first()->firstName() : 'админа';
    }

    /** Ещё нужна: сделка идёт, стоит на том же шаге, доп. просьба ждёт решения менеджера. */
    public static function stillDue(TakeApproval $a): bool
    {
        $deal = $a->deal()->first();
        if (! $deal?->isActive()) {
            return false;
        }
        $stage = $deal->offer?->unsetRelation('positions')->position(Track::Sale)?->stage_id;
        if ($a->kind === TakeApproval::EXTRA) {
            return ExtraAsk::open()->where('deal_id', $deal->id)->where('asks_manager', true)->whereKey($a->extra_ask_id)->exists();
        }

        return $stage !== null && $stage === $a->stage_id;
    }

    /**
     * Просьба модератора: можно ли так ответить, проверяем сразу (`TakeForManager::check`) — админ не должен получить невыполнимое.
     *
     * @param  array<string, mixed>  $fields  поля нашего исхода для «Уже согласился» и `skipped`
     */
    public static function ask(Offer $offer, string $kind, ?Outcome $exit, User $by, ?string $note, array $fields = []): TakeApproval
    {
        $deal = $offer->deal()->first();
        if (! $deal?->isActive() || ! $deal->buyer_id) {
            throw ValidationException::withMessages(['take' => 'Сделки нет']);
        }
        $stage = $offer->unsetRelation('positions')->position(Track::Sale)?->stage;
        $extra = null;
        if ($kind === TakeApproval::EXTRA) {
            $extra = ExtraAsk::open()->where('deal_id', $deal->id)->where('asks_manager', true)->latest('id')->first();
            if (! $extra) {
                throw ValidationException::withMessages(['take' => 'Ответ уже не нужен']);
            }
        } else {
            if (! $exit || ! $stage || $exit->stage_id !== $stage->id) {
                throw ValidationException::withMessages(['take' => 'Шаг уже другой, нужно обновить страницу']);
            }
            TakeForManager::check($offer, $kind === TakeApproval::CONSENT ? TakeForManager::agreeAfter($exit, $deal) : $exit);
        }
        $note = trim((string) $note) !== '' ? mb_substr(trim((string) $note), 0, 500) : null;

        return DB::transaction(function () use ($offer, $deal, $kind, $exit, $stage, $extra, $by, $note, $fields) {
            Deal::whereKey($deal->id)->lockForUpdate()->first();
            if (self::open($deal)) {
                throw ValidationException::withMessages(['take' => 'Уже ждём согласования']);
            }
            $a = TakeApproval::create(['deal_id' => $deal->id, 'offer_id' => $offer->id, 'kind' => $kind, 'exit_id' => $exit?->id,
                'stage_id' => $stage?->id, 'extra_ask_id' => $extra?->id, 'fields' => $fields ?: null, 'note' => $note,
                'asked_by' => $by->id, 'pinged_at' => now(), 'pings' => 1]);
            $a->setRelation('asker', $by)->setRelation('deal', $deal->loadMissing('buyer'));
            $offer->log(OfferEventType::Note, $by, ['text' => 'Попросили согласовать «'.$a->label().'» за менеджера'.($note ? ': '.$note : '')]);
            DB::afterCommit(fn () => self::ping($a));

            return $a;
        });
    }

    /**
     * Согласовать или нет — админ из CRM или Telegram. Под замком просьбы; уже решена — null. Не нужна — `void` и ошибка словами.
     * Согласовали — «Беру в работу» за менеджера от имени попросившего (в «Истории» — его и того, кто согласовал).
     */
    public static function decide(TakeApproval $approval, bool $approve, User $by): ?TakeApproval
    {
        abort_unless($by->isAdmin(), 403);
        $done = DB::transaction(function () use ($approval, $approve, $by) {
            $a = TakeApproval::whereKey($approval->id)->lockForUpdate()->first();
            if (! $a?->isOpen()) {
                return null;
            }
            if (! self::stillDue($a)) {
                self::close($a, TakeApproval::VOID, null);

                return $a;
            }
            $a->load(['asker', 'exit', 'deal.buyer', 'offer']);
            // Сначала закрыть: вход в шаг ответом за менеджера (`entered`) иначе снял бы её как ненужную.
            self::close($a, $approve ? TakeApproval::APPROVED : TakeApproval::DECLINED, $by);
            if ($approve) {
                $take = app(TakeForManager::class);
                $asker = $a->asker ?? $by;
                match ($a->kind) {
                    TakeApproval::EXTRA => $take->extra($a->deal, $asker),
                    TakeApproval::CONSENT => $take->consent($a->offer, $a->exit, $asker, (array) ($a->fields['payload'] ?? []), (bool) ($a->fields['skipped'] ?? false)),
                    default => $take->exit($a->offer, $a->exit, $asker),
                };
            }
            $a->offer->log(OfferEventType::Note, $by, ['text' => ($approve ? 'Согласовали' : 'Не согласовали').' «'.$a->label().'» за менеджера'
                .($a->asker ? ' (просьба: '.$a->asker->name.')' : '')]);

            return $a;
        });
        if ($done && $done->decision !== TakeApproval::VOID) {
            if ($approve && $done->asker) {
                TakeForManager::prompt($done->offer, $done->asker);
            }
            $done->asker && ! $done->asker->is($by) && $done->asker->notify(new TakeApprovalDecidedNotice($done));
        }

        return $done;
    }

    /** «Отозвать» — модератор передумал. */
    public static function withdraw(TakeApproval $approval, User $by): void
    {
        DB::transaction(function () use ($approval, $by) {
            $a = TakeApproval::whereKey($approval->id)->lockForUpdate()->first();
            if ($a?->isOpen()) {
                self::close($a, TakeApproval::WITHDRAWN, $by);
                $a->offer?->log(OfferEventType::Note, $by, ['text' => 'Отозвали просьбу согласовать «'.$a->label().'» за менеджера']);
            }
        });
    }

    /**
     * Раз в минуту (`offers:tick`): ненужные — `void`; без ответа 15 минут — сообщение заново внизу чата, ночью — не будим.
     *
     * @return int сколько напомнили
     */
    public static function sweep(?Carbon $now = null): int
    {
        $now ??= now();
        $sent = 0;
        foreach (TakeApproval::open()->orderBy('id')->get() as $a) {
            if (! self::stillDue($a)) {
                DB::transaction(function () use ($a) {
                    $locked = TakeApproval::whereKey($a->id)->lockForUpdate()->first();
                    $locked?->isOpen() && self::close($locked, TakeApproval::VOID, null);
                });

                continue;
            }
            if (self::quiet($now) || $a->pinged_at?->gt($now->copy()->subMinutes(self::EVERY))) {
                continue;
            }
            $a->update(['pinged_at' => $now, 'pings' => $a->pings + 1]);
            self::ping($a->load(['asker', 'exit', 'deal.buyer']), retract: true);
            $sent++;
        }

        return $sent;
    }

    /** Сделка сменила шаг (менеджер ответил сам, отменили, ушла дальше) — просьба не нужна, сообщения снимаются сразу. */
    public static function entered(StageEntered $e): void
    {
        if ($e->track !== Track::Sale) {
            return;
        }
        $a = TakeApproval::open()->where('offer_id', $e->offer->id)->first();
        if ($a && ! self::stillDue($a)) {
            self::close($a, TakeApproval::VOID, null);
        }
    }

    /** Ночь по Москве — повтор ждёт утра. */
    public static function quiet(Carbon $now): bool
    {
        $h = (int) $now->copy()->timezone('Europe/Moscow')->format('G');

        return $h >= self::QUIET_FROM || $h < self::QUIET_TO;
    }

    /** Предмет сообщений просьбы в Telegram — снять у всех, когда решена или пора напомнить. */
    public static function subject(TakeApproval $a): string
    {
        return 'take-approval:'.$a->id;
    }

    /** Сообщение и пуш тем, у кого спрашиваем; повтор — прежнее сообщение снимается, новое внизу чата звенит. */
    private static function ping(TakeApproval $a, bool $retract = false): void
    {
        if ($retract) {
            self::retract($a);
        }
        foreach (self::pinged() as $user) {
            $user->notify(new TakeApprovalNotice($a));
        }
    }

    private static function close(TakeApproval $a, string $decision, ?User $by): void
    {
        $a->update(['decided_at' => now(), 'decided_by' => $by?->id, 'decision' => $decision]);
        DB::afterCommit(fn () => self::retract($a));
    }

    private static function retract(TakeApproval $a): void
    {
        try {
            app(Retract::class)->subject(self::subject($a), 'просьба согласовать');
        } catch (Throwable $e) {
            Log::info('Telegram: просьба согласовать не снялась', ['approval' => $a->id, 'error' => $e->getMessage()]);
        }
    }
}

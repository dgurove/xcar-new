<?php

namespace App\Workflow\Actions;

use App\Notifications\SentOnce;
use App\Notifications\StalledStepNotice;
use App\Offers\Deal;
use App\Offers\DealTabs;
use App\Workflow\Position;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Carbon;

/**
 * Мягкое напоминание менеджеру (18.10.2026, владелец): шаг ждёт его без срока («Забрать автомобиль» у
 * Совкомбанка, «Укажите покупателя / цену / паспорт» на оплате) — раз в трое суток, днём, без красного и просрочки.
 * Отметка — `offer_positions.reminded_at`: у позиции без срока её больше никто не ставит. **Одно сообщение в день на
 * человека** (07.11.2026, владелец: «уведомления — только где нужен я»; по сделке отдельно выходило по 3–4 в день): всё, что
 * подошло, — списком; подошедшее после — завтра.
 *
 * Подписанный договор (22.12.2026, владелец: «каждую неделю»): шаг со сроком, но просьба уходила один раз — 34 машины у десяти
 * менеджеров стояли по три недели, а за ними и оплата Совкомбанку. Раз в неделю, тем же списком, пока файла нет
 * (`DealTabs::awaitsSigned`); и там, где договор отправляли мимо CRM (владелец: «оставить менеджеру»). Ручное «Напомнить менеджеру»
 * (`NudgeSignedContract`) начинает неделю заново.
 */
final class RemindStalled
{
    public const DAYS = 3;

    /** Подписанный договор — раз в неделю. */
    public const CONTRACT_DAYS = 7;

    /** Шаг просит подписанный договор — `Stage::aboutContract` в SQL. */
    private const CONTRACT_SQL = "exists (select 1 from workflow_stages cs where cs.id = offer_positions.stage_id and cs.asks = 'document'
        and coalesce(cs.name, '') || ' ' || coalesce(cs.ask_title, '') ~* 'договор|подписан')";

    /** @return int сколько напомнили */
    public function __invoke(): int
    {
        $now = Carbon::now();
        $msk = $now->copy()->setTimezone('Europe/Moscow');
        if ($msk->hour < 10 || $msk->hour >= 20) {
            return 0;
        }
        $edge = $now->copy()->subDays(self::DAYS);
        $week = $now->copy()->subDays(self::CONTRACT_DAYS);
        $due = collect();
        // Доп. просьба держит сделку (18.11.2026, `ExtraAsk`) — напоминать о шаге не о чем.
        foreach (Position::where('track', Track::Sale)->whereRaw('not '.\App\Offers\ExtraAsk::HOLDS_SQL)
            ->where(fn ($w) => $w
                ->where(fn ($q) => $q->whereNull('deadline_at')->whereRaw('not '.self::CONTRACT_SQL)->where('entered_at', '<=', $edge)
                    ->where(fn ($r) => $r->whereNull('reminded_at')->orWhere('reminded_at', '<=', $edge)))
                ->orWhere(fn ($q) => $q->whereRaw(self::CONTRACT_SQL)->where('entered_at', '<=', $week)
                    ->where(fn ($r) => $r->whereNull('reminded_at')->orWhere('reminded_at', '<=', $week))))
            ->with(['offer.deal.buyer', 'stage.exits'])->lazyById() as $position) {
            $deal = $position->offer?->deal;
            $ask = $deal?->buyer && $position->waitsFor() === WaitsFor::Manager ? self::ask($position, $deal->setRelation('offer', $position->offer)) : null;
            if ($ask) {
                $due->push(['position' => $position, 'deal' => $deal, 'ask' => $ask]);
            }
        }
        $sent = 0;
        foreach ($due->groupBy(fn ($r) => $r['deal']->buyer_id) as $buyerId => $mine) {
            // «Отправлено» и `reminded_at` — вместе с отправкой (`SentOnce`, одна транзакция): упало посреди — следующий тик.
            $sent += (int) SentOnce::run('workflow:stalled:'.$buyerId.':'.$msk->toDateString(), $now->copy()->addDays(2), function () use ($mine, $now) {
                $mine->first()['deal']->buyer->notify(new StalledStepNotice($mine->map(fn ($r) => [$r['deal'], $r['ask']])->values()->all()));
                $mine->each(fn ($r) => $r['position']->update(['reminded_at' => $now]));

                return true;
            });
        }

        return $sent;
    }

    /** Что сделать менеджеру на таком шаге; null — напоминать не о чем. */
    public static function ask(Position $position, Deal $deal): ?string
    {
        return match (true) {
            DealTabs::awaitsSigned($deal, $position) => 'Приложить договор',
            $position->stage->isPickupStep() => 'Забрать ТС',
            $position->stage->isPayStep() => match ($deal->invoiceGap()) {
                'buyer' => 'Указать покупателя',
                'price' => 'Указать цену продажи',
                'passport' => 'Нужны реквизиты',
                default => null,
            },
            default => null,
        };
    }
}

<?php

namespace App\Offers;

use App\Chats\StepAsk;
use App\Workflow\Position;
use App\Workflow\Requirement;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Ход на шаге связи с владельцем и получения идёт за контактом (04.12.2026, владелец по Haval H7 2611304906: «как он должен связаться
 * с владельцем, если у него ещё нет контакта?»), как ход подписания за договором (`PassTurnOnContract`). Пока менеджер, что забирает
 * сам, контакта не видел — ход наш (`Deal::awaitsContact`, `EnterStage`, дело «Показать контакты менеджеру» — `ContactDue`);
 * показали (`Disclose`, `SetManagerView`) — ход его: часы от сейчас, просьба шага и «Привет, нужно связаться…» в чат (`StepAsk`).
 * Скрыли контакт — ход снова наш, просьба снята.
 */
final class PassTurnOnContact
{
    /** Контакт показан — после коммита: флаг `manager_sees.contact` пишется в той же транзакции, что и показ. */
    public static function shown(Deal $deal): void
    {
        DB::afterCommit(function () use ($deal) {
            $deal = $deal->fresh();
            $position = $deal ? self::position($deal) : null;
            if (! $position || $position->waits_for !== WaitsFor::Us || ! $deal->isActive() || ! $deal->buyer_id || $deal->awaitsContact($position->stage)) {
                return;
            }
            // Ход наш по другой причине (везёт логистика, наш договор, письмо этапа) — не трогаем.
            if ($deal->carried() || $deal->awaitsOurContract($position->stage)) {
                return;
            }
            $position->update(['waits_for' => null, 'deadline_at' => Binding::stageDeadline($deal->offer, $deal, $position->stage->waits_for, $position->stage->deadlineFor($deal->offer, Carbon::now()), $position->stage),
                'reminded_at' => null, 'overdue_at' => null]);
            $open = Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->exists();
            if (! $open && $position->stage->awaitsManager($deal)) {
                StepAsk::post(Requirement::askFor($deal, $position->stage, $position));
            }
        });
    }

    /**
     * Сделки, что застряли нашим ходом на получении (22.12.2026, Krone 2611244522: контакт показали 27.11, до правила 04.12, — менеджер
     * забирает сам и контакт видит, а ход стоял наш, без срока и без задачи у кого бы то ни было): ход — менеджеру.
     * @return Collection<int, Deal>
     */
    public static function stuck(): Collection
    {
        return Deal::active()->whereNotNull('buyer_id')->with(['offer.positions.stage.exits.to', 'buyer'])
            ->whereHas('offer.positions', fn ($q) => $q->where('track', Track::Sale)->where('waits_for', WaitsFor::Us))->get()
            ->filter(function (Deal $deal) {
                $stage = $deal->offer?->position(Track::Sale)?->stage;

                return $stage?->handsStep() && $deal->buyerPicksUp() && ! $deal->offer->pickedUp()
                    && ManagerView::sees($deal, ManagerView::CONTACT) && ! $deal->awaitsContact($stage) && ! $deal->awaitsOurContract($stage);
            })->values();
    }

    /** Контакт скрыли (или его не было, а ход ушёл менеджеру): ход снова наш, без часов, просьба снята. */
    public static function recalled(Deal $deal): void
    {
        $deal = $deal->fresh();
        $position = $deal ? self::position($deal) : null;
        if (! $position || $position->waits_for === WaitsFor::Us || ! $deal->awaitsContact($position->stage)) {
            return;
        }
        $position->update(['waits_for' => WaitsFor::Us, 'deadline_at' => null, 'reminded_at' => null, 'overdue_at' => null]);
        Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->get()->each->delete();
    }

    /** Позиция продажи на шаге связи с владельцем или получения (`Stage::handsStep`). */
    private static function position(Deal $deal): ?Position
    {
        $position = Position::where('offer_id', $deal->offer_id)->where('track', Track::Sale)->with('stage.exits.to')->first();

        return $position?->stage && $position->stage->handsStep() ? $position : null;
    }
}

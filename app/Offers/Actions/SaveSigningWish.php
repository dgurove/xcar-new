<?php

namespace App\Offers\Actions;

use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Offers\Signing;
use App\Users\User;
use App\Workflow\Actions\AnswerRequirement;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Requirement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * С 01.12.2026 — только день (`signing_wish.days`): время спрашиваем у поставщика письмом «есть ли время» (`Template::askTime`).
 * Прежде — когда покупатель сможет подписать договор — слоты «день + час», сколько угодно (11.11.2026, Альфа: «напишите желаемую дату и
 * время»; владелец: «в одни дни может в 12 и 14, в другие только в 9 и 16»): `deals.signing_wish.slots`, в письме записи —
 * «в четверг 12.11 в 12:00 или 14:00, в пятницу 13.11 в 9:00» (`Signing::wishWords`), какое подтвердили — вносим
 * шторкой «Запись подтверждена» (`ConfirmSigning`). Пока поставщик готовит договор — только сохраняем, «Время подписания»
 * потом пройдёт само (`ApplySigningWish`); на самом выборе — сразу ответ шага (`pass`). Менеджер или сотрудник за него.
 */
final class SaveSigningWish
{
    public function __construct(private AnswerRequirement $answer, private TakeExit $take) {}

    /**
     * @param  list<string>  $slots  дни «2026-12-02» — из ряда рабочих дней филиала (`Signing::workdays`, 01.12.2026, владелец: «сначала
     *                       спрашиваем у менеджера дату, потом страховую — есть ли в этот день время»); прежние «2026-11-12 9:00» — из сетки
     */
    public function __invoke(Deal $deal, User $by, array $slots, bool $staff = false): Deal
    {
        abort_unless($deal->isActive() && $deal->signing_at === null, 404);
        // Поставщику уже написали про названный день (шаг записи, письмо ушло) — другой день молча не встаёт (11.12.2026: до письма
        // поменять можно, письмо возьмёт новый).
        $position = $deal->offer->unsetRelation('positions')->position();
        if (Signing::awaitsSlots($position?->stage) && in_array($position->letterStatus(), ['sent', 'replied'], true)) {
            throw ValidationException::withMessages(['slots' => 'Поставщику уже написали об этом дне, поменять можно через чат сделки']);
        }
        $given = array_map(fn ($s) => trim((string) $s), $slots);
        $days = array_values(array_intersect(Signing::workdays($deal)->map(fn (Carbon $d) => Signing::dayKey($d))->all(), $given));
        $grid = Signing::grid($deal)->flatten()->map(fn (Carbon $c) => Signing::slotKey($c))->all();
        $slots = array_values(array_intersect($grid, $given));
        if ($days === [] && $slots === []) {
            throw ValidationException::withMessages(['slots' => 'Нужен хотя бы один день']);
        }
        $wish = $days !== [] ? ['days' => $days] : ['slots' => $slots];

        return DB::transaction(function () use ($deal, $by, $wish, $staff) {
            $deal->update([
                'signing_wish' => $wish + ['by' => $by->id, 'saved_at' => now()->toIso8601String()],
                'signing_asked_at' => $deal->signing_asked_at ?? now(),
                // Назвал своё — письмо записи с ним, а не «предложите другое» (`Signing::letterTemplate`).
                'signing_declined' => null,
            ]);
            // Шаг уже просит время — это и есть ответ; нет — менеджер сказал заранее, тоже ходом в чате (03.12.2026, `ManagerSays`), и это
            // предварительно (11.12.2026: окончательное — когда поставщик пригласит).
            $stage = $deal->offer->unsetRelation('positions')->position()?->stage;
            $picks = Signing::picks($stage);
            $prelim = Signing::asksTime($stage?->loadMissing('exits.to.exits'));
            $deal->offer->log(OfferEventType::Note, $by, ['text' => ($prelim ? 'Предварительный день подписания: ' : 'Покупатель может подписать: ').Signing::wishLine($deal)]);
            $say = ($prelim ? 'Предварительный день подписания: ' : 'Могу подписать: ').Signing::wishLine($deal->fresh());
            if ($picks) {
                $this->pass($deal, $by, $staff, $say);
            } elseif (($own = ! $staff && $by->id === $deal->buyer_id) || ($by->canEditDeals() && $deal->buyer_id)) {
                // Ответом на вопрос о дне в чате (12.12.2026: строки «✓ Покупатель может …» под ним больше нет); за менеджера — от
                // сотрудника «За менеджера: …» в чат менеджера.
                \App\Chats\ManagerSays::post($deal->offer, $by, $own ? $say : 'За менеджера: '.$say, Signing::askMessage($deal), [], $own ? $by : $deal->buyer);
            }
            Disclose::publish($deal);

            return $deal->refresh();
        });
    }

    /** «Время согласовано» по названным дням и времени: ответ менеджера, за него — сотрудником или самим (`ApplySigningWish`). */
    /** @param  ?string  $say  слова менеджера в чат (`StepAsk::answer`): «Могу подписать: …», «Не подходит …» */
    public function pass(Deal $deal, ?User $by, bool $staff, ?string $say = null): void
    {
        $exit = $deal->offer->position()?->stage?->loadedExits()->first(fn ($e) => Signing::pickExit($e));
        if (! $exit) {
            return;
        }
        $req = $deal->openRequirement()->where('stage_id', $exit->stage_id)->first();
        if (! $staff && $req && $by) {
            ($this->answer)($req, $exit, $by, [], $say ? ['say' => $say] : []);

            return;
        }
        // Названо самим менеджером сделки — его ответ, не «за менеджера» (24.11.2026, `ApplySigningWish`).
        $own = $by !== null && $by->id === $deal->buyer_id;
        Requirement::closeOpen($deal, $exit->stage_id, ['exit' => $exit->label, 'closed_by' => $by && ! $own ? 'staff' : 'wish', 'by' => $by?->id] + ($say ? ['say' => $say] : []));
        ($this->take)($deal->offer, $exit, Actor::Manager, $by, $own ? [] : ['for' => 'manager']);
    }
}

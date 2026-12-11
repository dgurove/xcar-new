<?php

namespace App\Offers\Actions;

use App\Offers\Estimate;
use App\Offers\EstimateLock;
use App\Offers\EstimateState;
use App\Offers\Events\EstimatesAsked;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Users\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Отдать менеджеру на оценку» (11.10.2026, начальник): черновик без цены продажи — одному или нескольким менеджерам, у
 * каждого 48 часов. Черновик с ценой («Оцененные», «Спросить менеджеров») — на корректировку: «Согласен» или своя цена. Пока машина на оценке, на фото знак, а шеринг закрыт тому, кто оценивает: знак ставит оценка и помнит это
 * (`share_locked_by_estimate`), чтобы снять его самой (`CloseEstimates`); галку «Запретить шеринг» она не трогает (`EstimateLock`).
 */
final class AskEstimates
{
    /**
     * @param  iterable<User>  $managers
     * @param  array<int, bool>  $declared  кому показать заявленную (id => да/нет); нет в карте — показать
     * @param  int  $days  сколько дней на оценку (`Estimate::DAYS`)
     * @param  int|null  $exclusive  эксклюзив после оценки, дней (`FirstLook`): только одному и только оценка, не корректировка
     * @param  bool  $pack  часть пачки: уведомит менеджера тот, кто собрал пачку, одним на всю (`EstimatesPackNotice`)
     */
    public function __invoke(Offer $offer, iterable $managers, ?User $by, array $declared = [], int $days = 2, ?int $exclusive = null, bool $pack = false): Collection
    {
        // Без цены продажи — оценка; с ценой (вкладка «Оцененные», 11.10.2026) — корректировка: её цена в `base_price`.
        if ($offer->state !== OfferState::Draft || $offer->isScheduled()) {
            throw ValidationException::withMessages(['managers' => 'Спросить можно черновик, пока он не в слоте']);
        }
        // Пустой черновик («ТС» без марки и фото — номер и сумма из СМС) менеджеру оценить нечем (17.11.2026, `Offer::estimable`).
        if (! $offer->isEstimable()) {
            throw ValidationException::withMessages(['managers' => 'Нечего оценивать, у ТС нет ни марки, ни фото. Сначала нужны данные (лот, письмо)']);
        }
        $base = $offer->asking_price ?: null;
        $managers = collect($managers)->filter(fn (User $u) => $u->isManager())->unique('id');
        if ($managers->isEmpty()) {
            throw ValidationException::withMessages(['managers' => 'Менеджер не выбран']);
        }

        $created = DB::transaction(function () use ($offer, $managers, $by, $base, $declared, $days, $exclusive) {
            $open = $offer->estimates()->open()->pluck('user_id')->all();
            // Эксклюзив — только когда оценивает один: ни других новых, ни уже открытых просьб (ревью 02.11.2026: «Отдать
            // ещё» одному при двух думающих давало ему эксклюзив, и его оценка закрыла их).
            // Вопрос «Эксклюзив: Нет / 3 / 5 / 7» задан (один, никто не думает, не корректировка) — ответ «Нет» хранится как 0, решение
            // принято (24.11.2026: `null` читался «не решали», и пачка «Оцененных» не выпускала 9 машин, `Exclusive::undecided`).
            $offered = $managers->count() === 1 && $open === [] && ! $base;
            $exclusive = $offered ? (int) $exclusive : null;
            $created = $managers->reject(fn (User $u) => in_array($u->id, $open, true))->map(fn (User $u) => Estimate::create([
                'offer_id' => $offer->id, 'user_id' => $u->id, 'asked_by' => $by?->id,
                'state' => EstimateState::Asked, 'due_at' => now()->addDays($days), 'base_price' => $base,
                'show_declared' => $declared[$u->id] ?? true, 'exclusive_days' => $exclusive,
            ]))->values();
            if ($created->isNotEmpty()) {
                // Эксклюзив прежней просьбы не гасится (09.11.2026, `Exclusive`): обещанное за оценку снимают только явно.
                EstimateLock::lock($offer);
            }
            if ($created->isNotEmpty()) {
                $offer->log(OfferEventType::Estimate, $by, array_filter(['do' => 'asked', 'users' => $created->map(fn ($e) => $e->user_id)->all(), 'base' => $base,
                    'hidden' => $created->reject(fn ($e) => $e->show_declared)->map(fn ($e) => $e->user_id)->values()->all()]));
            }

            return $created;
        });

        if ($created->isNotEmpty()) {
            EstimatesAsked::dispatch($offer, $created->each->setRelation('offer', $offer), $by, $pack);
        }

        return $created;
    }
}

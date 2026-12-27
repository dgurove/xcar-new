<?php

namespace App\Offers;

use App\Logistics\Transport;
use App\Mail\Message;
use App\Tasks\Kind;
use App\Tasks\Task;
use Illuminate\Support\Collection;

/**
 * «Ответить по факту (N)» в стопке «Ответить про вывоз» (27.12.2026, владелец: «ответить и закрыть», можно пачкой): поставщики месяцами
 * спрашивают «а это вывезли?» по давно вывезенным машинам. Задачи стопки, где ответ — один факт без вложений и оговорок
 * (`LetterAnswer::plainFact`). Отправляет человек, каждый ответ — в свою ветку (`Actions\AnswerLetter`).
 */
final class FactReplies
{
    /**
     * @param  Collection<int, Task>  $tasks  задачи стопки
     * @return Collection<int, array{offer: Offer, letter: Message, words: string, text: string}>
     */
    public static function of(Collection $tasks): Collection
    {
        $tasks = $tasks->filter(fn (Task $t) => $t->offer && ! $t->snoozed() && in_array($t->kind, [Kind::LetterPickup, Kind::PickupMail], true));
        if ($tasks->isEmpty()) {
            return collect();
        }
        $leads = ReplyReview::leads();
        $wrote = Transport::query()->supplierWrote()->whereIn('car_id', $tasks->pluck('offer.car_id'))->with('supplierLetter.attachments')->get()->keyBy('car_id');

        return $tasks->map(function (Task $t) use ($leads, $wrote) {
            $lead = $t->kind === Kind::LetterPickup ? $leads->get($t->offer_id) : null;
            $letter = $lead['letter'] ?? ($t->kind === Kind::PickupMail ? $wrote->get($t->offer->car_id)?->supplierLetter : null);
            // Ещё просят и другое — отвечают в машине, а не пачкой.
            if (! $letter || ! empty($lead['also'])) {
                return null;
            }
            $answer = LetterAnswer::for($t->offer, $letter, $lead['topic'] ?? LetterTopic::Pickup);

            return $answer?->plainFact() && ! LetterAnswer::sending($letter)
                ? ['offer' => $t->offer, 'letter' => $letter, 'words' => InsurerReplies::words($letter), 'text' => $answer->text] : null;
        })->filter()->values();
    }

    /** Все такие задачи сотрудников — ими сверяется отправка: админ отвечает и за стопку сотрудника. @return Collection<int, array{offer: Offer, letter: Message, words: string, text: string}> */
    public static function all(): Collection
    {
        return self::of(Task::open()->staff()->whereIn('kind', [Kind::LetterPickup->value, Kind::PickupMail->value])->with(['offer.vendor', 'offer.car'])->get());
    }
}

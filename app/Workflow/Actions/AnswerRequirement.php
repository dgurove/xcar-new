<?php

namespace App\Workflow\Actions;

use App\Offers\Actions\AnswerParallel;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Users\User;
use App\Workflow\Actor;
use App\Workflow\Asks;
use App\Workflow\Outcome;
use App\Workflow\Requirement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Ответ менеджера: нажатая кнопка плюс поля или документ. Двигает оффер его исходом. */
final class AnswerRequirement
{
    public function __construct(private TakeExit $takeExit) {}

    /**
     * @param  array<string, mixed>  $extra  в ответ сверх выхода и полей: `say` — слова менеджера в чат (`StepAsk::answer`), `chat` —
     *                                       ответ файлом из чата (файлы уже там)
     */
    public function __invoke(Requirement $requirement, Outcome $exit, User $by, array $fields = [], array $extra = []): Requirement
    {
        return DB::transaction(function () use ($requirement, $exit, $by, $fields, $extra) {
            $requirement = Requirement::whereKey($requirement->id)->lockForUpdate()->firstOrFail();
            if ($requirement->user_id !== $by->id || ! $requirement->isOpen()) {
                throw ValidationException::withMessages(['exit' => 'Ответ уже не нужен']);
            }
            if ($exit->stage_id !== $requirement->stage_id || $exit->actor !== Actor::Manager) {
                throw ValidationException::withMessages(['exit' => 'Шаг уже другой, нужно обновить страницу']);
            }

            // «Оплатил, документ приложен» — с городом подписания (25.11.2026, `Deal::signingCityGap`).
            if ($exit->isPayExit() && ($deal = \App\Offers\Deal::find($requirement->deal_id)) && ($gap = $deal->signingCityGap($requirement->stage))) {
                throw ValidationException::withMessages(['signing_city' => $gap]);
            }

            $answer = [];
            if ($requirement->asks === Asks::Fields) {
                foreach ($requirement->fields as $field) {
                    $value = trim((string) ($fields[$field['key']] ?? ''));
                    if ($value === '') {
                        throw ValidationException::withMessages(["fields.{$field['key']}" => 'Нужно заполнить']);
                    }
                    // Дата со временем (Альфа, «Время подписания») — одним видом, словами её рисует `Requirement::shown`.
                    if (($field['type'] ?? '') === 'datetime') {
                        try {
                            $value = \Illuminate\Support\Carbon::parse($value)->format('Y-m-d H:i');
                        } catch (\Throwable) {
                            throw ValidationException::withMessages(["fields.{$field['key']}" => 'Нужны дата и время']);
                        }
                    }
                    $answer[$field['key']] = $value;
                }
            }
            // Время подписания — только выбранным временем или названными днями и временем (`PickSigningTime`, `SaveSigningWish`).
            if (\App\Offers\Signing::pickExit($exit) && ! $requirement->deal?->signing_at && ! ($requirement->deal && (\App\Offers\Signing::named($requirement->deal) || \App\Offers\Signing::declined($requirement->deal)->isNotEmpty()))) {
                throw ValidationException::withMessages(['exit' => 'Время не выбрано']);
            }
            if (Deal::closes($exit) && ($blocker = $requirement->deal?->closeBlocker())) {
                throw ValidationException::withMessages(['exit' => $blocker]);
            }
            if ($requirement->asks === Asks::Document && $requirement->getMedia('files')->isEmpty()) {
                throw ValidationException::withMessages(['files' => 'Нужен документ']);
            }
            // Данные покупателя для счёта (03.11.2026): шаг проходит сам, когда они есть, — кнопкой без них нельзя.
            if ($requirement->asks === Asks::Buyer && ! $requirement->deal?->contract?->buyer?->party?->readyAsBuyer()) {
                throw ValidationException::withMessages(['exit' => 'Сначала данные покупателя со сканом паспорта']);
            }

            // Параллельная сделка (07.11.2026): ответ двигает только её теневой шаг, машину — нет.
            if ($requirement->deal?->isParallel()) {
                app(AnswerParallel::class)($requirement, $exit, $by, $answer);

                return $requirement->refresh();
            }

            $requirement->update(['done_at' => now(), 'answer' => ['exit' => $exit->label, 'fields' => $answer] + $extra]);
            // «Беру в работу» / «Я передумал» на согласии решает и доп. просьбу (18.11.2026, владелец: «окнул и сразу нажал — чтобы не
            // спрашивать его заново, берёт ли он в работу»).
            $requirement->deal && app(\App\Offers\Actions\SettleExtraAsk::class)->consentAnswered($requirement->deal, $exit, $by);
            ($this->takeExit)($requirement->offer, $exit, Actor::Manager, $by, $answer);
            $requirement->offer->log(OfferEventType::RequirementAnswered, $by, ['exit' => $exit->label, 'fields' => $answer]);

            return $requirement;
        });
    }
}

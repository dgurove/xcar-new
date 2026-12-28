<?php

namespace App\Workflow;

use App\Logistics\Transport;
use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\DealTabs;
use App\Offers\LetterTopic;
use App\Offers\Offer;
use App\Offers\ReplyReview;
use App\Offers\SupplierLetters;
use App\Support\ShowMemo;
use App\Tasks\Kind;
use App\Tasks\Task;

/**
 * Что сделать по машине сейчас — одна дверь для «Хода сделки» (22.12.2026, владелец по Krone 553219/2026: «задача — отправить договор,
 * а в ходе сделки ваще какая-то левая херня», «из-за этого тупняка задачи и копятся»). Это открытая задача сотрудника по машине: у неё
 * одно дело (`Tasks\Sync::plan`), и текущий шаг пути говорит его же — заголовком (`heading`), сроком с исполнителями и лаймовой
 * кнопкой; `todo` стоит в разметке шага (`data-now`), и `tasks:audit` сверяет: у каждой задачи её действие в шаге есть.
 *
 * Письмо поставщика (ответ по сделке и о вывозе) — своим шагом на месте текущего, этап ждёт следом (`separate`), как «Переоценка» и
 * «Доп. просьба»: плашку письма сняли 03.12.2026 вместе с кнопкой, и 49 писем стояли задачами, которые негде закрыть. Ответ на письмо
 * самого шага — в шаге, над его исходами: письмо и есть его исход.
 */
final class Now
{
    private function __construct(public readonly Task $task, public readonly string $todo, private readonly ?Message $letter) {}

    /** Дело машины — глазами сотрудника сделок; у остальных и без задачи — null. */
    public static function of(Offer $offer): ?self
    {
        if (! auth()->user()?->canEditDeals()) {
            return null;
        }

        return ShowMemo::get('now:'.$offer->id, function () use ($offer) {
            $task = Task::openOnCar($offer->id)
                ->reject(fn (Task $t) => $t->isManual() || $t->kind === Kind::Manager || ($t->kind->lane() && $t->kind !== Kind::PickupMail))
                ->sortBy(fn (Task $t) => [$t->snoozed() ? 1 : 0, $t->quiet ? 9 : $t->kind->turn(), $t->id])->first();

            // Раскладка догоняет действие за секунды (22.12.2026, 2610182309: письмо ушло, шаг ждёт поставщика, а задача «Отправить чек» ещё
            // открыта): дело сделки сверяем с самой сделкой — разошлись, значит уже сделано, шаг говорит своё.
            if ($task && str_starts_with($task->key, 'deal:') && ($deal = self::deal($offer))
                && (DealTabs::rows(collect([$deal->setRelation('offer', $offer)]))->first()['todo']['key'] ?? null) !== self::todoOf($task)) {
                return null;
            }

            return $task ? new self($task, self::todoOf($task), $task->snoozed() ? null : self::letterOf($task, $offer)) : null;
        });
    }

    /** Дело из ключа задачи: `deal:12:contract:unpaid` → `contract:unpaid`, `pickup:7:mail` → `mail`, `supplier-pay:5:2026-12-21` → само. */
    public static function todoOf(Task $task): string
    {
        if (str_starts_with($task->key, 'supplier-pay:')) {
            return 'supplier-pay';
        }

        return explode(':', $task->key, 3)[2] ?? $task->kind->value;
    }

    private static function letterOf(Task $task, Offer $offer): ?Message
    {
        if (str_starts_with($task->key, 'pickup:') && $task->kind === Kind::PickupMail) {
            return Transport::whereKey((int) explode(':', $task->key)[1])->supplierWrote()->with('supplierLetter.attachments')->first()?->supplierLetter;
        }
        if (! str_contains($task->key, ':reply:')) {
            return null;
        }
        $deal = self::deal($offer);
        if ($deal && ($lead = ReplyReview::leadOf($deal))) {
            return $lead['letter'];
        }
        // Разбор закрыт, а ответ на письмо шага ещё ждёт исхода (`payload.reply_at`) — последнее письмо поставщика после нашего.
        $position = $offer->position(Track::Sale);

        return $position ? SupplierLetters::replies($offer, $position->letterAt() ?? $position->entered_at)->first() : null;
    }

    private static function deal(Offer $offer): ?Deal
    {
        return $offer->deal?->isActive() ? $offer->deal : null;
    }

    /** Письмо поставщика, что надо разобрать (отложенное — нет: этап показывает своё). */
    public function letter(): ?Message
    {
        return $this->letter;
    }

    /** О вывозе (`Logistics\PickupMail`) — закрывает его «Прочитано» вывоза. */
    public function aboutPickup(): bool
    {
        return $this->task->kind === Kind::PickupMail;
    }

    /** Письмо — своим шагом перед этапом; ответ на письмо самого шага — внутри него. */
    public function separate(Position $position): bool
    {
        // Отказ и отдельная просьба («пришлите паспорт», «вывезли?») — тоже своим шагом: исходы этапа на неё не ответ.
        return $this->letter !== null && ($this->aboutPickup() || $this->topic()->aside() || $position->letterStatus() !== 'replied');
    }

    /** Чего хочет поставщик (`LetterTopic`) — из ключа задачи; у письма о вывозе до сделки — вывоз. */
    public function topic(): LetterTopic
    {
        return $this->aboutPickup() ? LetterTopic::Pickup : (LetterTopic::tryFrom(explode(':', $this->todo, 2)[1] ?? '') ?? LetterTopic::Read);
    }

    /** Что с письмом сделать (`LetterTopic::action`): declined, invoice, answer, show, read. */
    public function action(): string
    {
        return $this->topic()->action();
    }

    /**
     * Заголовок текущего шага — дело глаголом, теми же словами, что стопка задач; имя этапа — мелкой строкой над ним. null — говорит сам
     * этап: ход не наш, дело стоит своей строкой (письмо о вывозе) или шагом (переоценка, доп. просьба).
     */
    public function heading(): ?string
    {
        if ($this->task->snoozed()) {
            return null;
        }
        $title = $this->task->title;
        $stage = str_starts_with($this->todo, 'stage:') ? substr($this->todo, 6) : null;

        return match (true) {
            // Не «Письмо поставщика», а что с ним сделать (27.12.2026, владелец: «непонятно, что именно делать нужно»).
            $this->letter !== null => $this->topic()->task(),
            $this->todo === 'contract:missing' => 'Заполнить договор',
            $this->todo === 'contract:check' => $title,
            in_array($this->todo, ['contract:unread', 'gap:unread'], true) => 'Внести данные покупателя',
            str_starts_with($this->todo, 'contract:') => 'Отправить договор',
            $this->todo === 'handed-unpaid' => 'Проверить, кто купил ТС',
            $this->todo === 'verify:files' => 'Заполнить реквизиты из файлов',
            $this->todo === 'verify' => 'Проверить реквизиты',
            $this->todo === 'ask-consent' => 'Спросить менеджера',
            // Срок поставщика вышел (`Tasks\Sources\SupplierPay`): платит менеджер — узнать у него, а не проверять выписку.
            $this->todo === 'supplier-pay' => 'Узнать об оплате счёта',
            in_array($this->task->kind, [Kind::PayCheck, Kind::FeeCheck], true) => $this->task->kind->label(),
            $this->task->kind === Kind::AcceptAgreed => $this->task->kind->label(),
            $stage !== null => DealTabs::TODO_TITLES[$stage] ?? $title,
            // «Написать поставщику: проявить интерес» — в шаге хватает самого дела.
            str_starts_with($this->todo, 'letter-agree:') || str_starts_with($this->todo, 'letter:') => mb_ucfirst(trim(last(explode(':', $title)))),
            $this->todo === 'bounced' => 'Написать поставщику снова',
            str_starts_with($this->todo, 'gap:'), in_array($this->todo, ['requisites', 'contact'], true) => $title,
            default => null,
        };
    }
}

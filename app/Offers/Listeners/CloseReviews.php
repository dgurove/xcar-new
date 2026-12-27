<?php

namespace App\Offers\Listeners;

use App\Mail\Direction;
use App\Mail\Events\MessageParsed;
use App\Mail\Events\MessageSent;
use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\ReplyReview;
use App\Users\User;
use App\Workflow\Events\StageEntered;
use App\Workflow\Track;
use Illuminate\Events\Dispatcher;

/**
 * Письмо поставщика разобрано не только кнопками плашки (10.11.2026, начальник по Volvo 01527: сделка стояла «Ваш ход →
 * Разобрать ответ», хотя письмо в Альфу ушло и ждали её). На проде из 29 разборов кнопками закрыли 4: письмо разбирают делом —
 * нажимают шаг или отвечают поставщику, — а разбор висел и держал «наш ход» поверх любого этапа (`Position::replyPending`).
 * Теперь разобрано, когда сотрудник:
 * - сдвинул шаг сделки после письма (`StageEntered` с ним; шаг из «Показать менеджеру» закрывает `Disclose` сам);
 * - ответил поставщику в той же ветке после письма (`MessageSent`) — любым письмом, не только письмом шага: «ГОТС поступили на
 *   реализацию, подтвердите актуальность» — запрос к нам, наш ответ на него и есть разбор;
 * - ответил из своей почты с копией на наш ящик (`MessageParsed`, 23.11.2026: Катя ведёт Совкомбанк с личного адреса, deal@ — в
 *   копии; письмо входящее, но наше — `Message::isOurs`, а разбор висел: из 35 разборов Совкома 7 уже были отвечены так);
 * - ответил из самого ящика (deal@) почтовой программой или с телефона (04.12.2026, BMW X5 2611244523: «Судом уже грозятся» висело
 *   в «Прочитать», хотя ответили через два часа): письмо пришло синком «Отправленных» — исходящее без автора и без `sent_at`
 *   (то, что шлёт CRM, их ставит; наши автописьма разбор не закрывают), кто ответил — неизвестно.
 * Вопрос, что показали менеджеру (`ReplyReview::ASKED`, 27.12.2026), и вернувшийся от него закрывает только ответ поставщику или «Ответ не
 * нужен»: шаг сделки на «пришлите паспорт» не ответ.
 * Шаг менеджера разбор не гасит — менеджер письма не видел. В «Истории» — чем разобрано.
 */
final class CloseReviews
{
    public function subscribe(Dispatcher $events): array
    {
        return [StageEntered::class => 'step', MessageSent::class => 'answered', MessageParsed::class => 'staffMail'];
    }

    public function step(StageEntered $e): void
    {
        if ($e->track !== Track::Sale || $e->letter || ! $e->by?->isStaff()) {
            return;
        }
        $deal = $e->deal ?? $e->offer->deal;
        $deal && self::close($e->offer, ReplyReview::pending()->whereNull('asked_at')->where('deal_id', $deal->id), $e->by, 'шагом «'.($e->exit?->label ?? $e->to->name).'»');
    }

    public function answered(MessageSent $e): void
    {
        $m = $e->message;
        if ($m->direction !== Direction::Out || ! ($by = $m->author) || ! $by->isStaff() || ! ($offer = $m->thread?->offer)) {
            return;
        }
        $deal = Deal::where('offer_id', $offer->id)->active()->first();
        $at = $m->sent_at ?? $m->date_at ?? now();
        $deal && self::close($offer, self::answeredBy($deal, $m, $at), $by, 'ответом поставщику');
    }

    public function staffMail(MessageParsed $e): void
    {
        $m = $e->message;
        $box = $m->direction === Direction::Out && $m->created_by === null && $m->sent_at === null && ! self::forward($m);
        $by = $m->direction === Direction::In ? self::staffSender($m) : null;
        if ((! $by && ! $box) || ! ($offer = $m->thread?->offer)) {
            return;
        }
        $deal = Deal::where('offer_id', $offer->id)->active()->first();
        $deal && self::close($offer, self::answeredBy($deal, $m, $m->date_at ?? now()), $by, 'ответом поставщику из почты');
    }

    /**
     * На что отвечает письмо: письма его ветки не новее него; ответ с другого ящика ложится новой веткой (`Composer::create`) — тогда ветки
     * письма, на которое отвечали (27.12.2026); и двойники тех же писем из второго ящика (`Mail\Twins`) — иначе разбор всплывал снова.
     */
    private static function answeredBy(Deal $deal, Message $m, \DateTimeInterface $at): \Illuminate\Support\Collection
    {
        $threads = array_filter([$m->thread_id, $m->in_reply_to ? Message::where('message_id', $m->in_reply_to)->whereHas('thread', fn ($q) => $q->where('offer_id', $deal->offer_id))->value('thread_id') : null]);
        $open = ReplyReview::open()->where('deal_id', $deal->id)->where('message_id', '!=', $m->id)->with('message.attachments')->get()->filter(fn (ReplyReview $r) => $r->message !== null);
        $hit = $open->filter(fn (ReplyReview $r) => in_array($r->message->thread_id, $threads, true) && $r->message->date_at?->lte($at));
        $keys = $hit->map(fn (ReplyReview $r) => \App\Mail\Twins::key($r->message))->all();

        return $open->filter(fn (ReplyReview $r) => in_array(\App\Mail\Twins::key($r->message), $keys, true))->values();
    }

    /**
     * Сотрудник, что написал письмо со своего адреса (адрес — его почта в профиле). Пересланное письмо поставщика — не ответ:
     * ни пересылка по заголовку `Sender` (`isForwardedByStaff`), ни «Fwd:» в теме, ни «Пересылаемое сообщение» первой строкой.
     */
    public static function staffSender(Message $m): ?User
    {
        $email = mb_strtolower(trim((string) $m->from_email));
        if ($email === '' || ! in_array($email, Message::ownEmails(), true) || self::forward($m)) {
            return null;
        }
        $user = User::whereRaw('lower(email) = ?', [$email])->first();

        return $user?->isStaff() ? $user : null;
    }

    /** Пересланное письмо поставщика — не ответ: заголовок `Sender` (`isForwardedByStaff`), «Fwd:» в теме, «Пересылаемое сообщение». */
    private static function forward(Message $m): bool
    {
        return $m->isForwardedByStaff() || preg_match('/^\s*(?:fwd?|пересл)/iu', (string) $m->subject)
            // Пересылка с mail.ru тему не меняет: «-------- Пересылаемое сообщение --------» в начале тела.
            || preg_match('/^\s*(?:-{3,}\s*)?(?:Пересылаемое сообщение|Forwarded message|Original Message|Исходное сообщение)/iu', $m->replyText());
    }

    private static function close(Offer $offer, $reviews, ?User $by, string $how): void
    {
        $done = ReplyReview::finish($reviews, $by);
        $done && $offer->log(OfferEventType::Note, $by, ['text' => ($done > 1 ? 'Письма разобраны ' : 'Письмо разобрано ').$how]);
    }
}

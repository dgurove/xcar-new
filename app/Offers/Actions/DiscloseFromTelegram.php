<?php

namespace App\Offers\Actions;

use App\Offers\DiscloseDraft;
use App\Offers\LetterFiles;
use App\Offers\LetterView;
use App\Offers\ManagerView;
use App\Offers\ReplyReview;
use App\Offers\SupplierPhones;
use App\Users\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * «Показать менеджеру» из Telegram (11.12.2026, `Telegram\LetterShow`) — черновик показа: открыть с тем, что окно «Что видит менеджер»
 * ставит само (`LetterView`), поменять текст, отменить, отправить через ту же дверь, что окно CRM (`SetManagerView`, одно письмо).
 * Отправка — один раз: черновик захватывается одной записью (`sending`), письмо — замком, и под замком ещё раз проверяется, что разбор
 * ждёт (двойное нажатие, два сотрудника, бот и CRM сразу — второй показ не уходит).
 */
final class DiscloseFromTelegram
{
    public const SENT = 'sent';

    public const GONE = 'gone';

    public const BUSY = 'busy';

    public function __construct(private SetManagerView $set) {}

    /** Свой открытый черновик того же письма — тот же; нет — новый. */
    public function open(ReplyReview $review, User $user, int $chatId): DiscloseDraft
    {
        $open = DiscloseDraft::where('user_id', $user->id)->where('message_id', $review->message_id)->where('state', DiscloseDraft::DRAFT)->latest('id')->first();
        if ($open) {
            return $open;
        }
        $deal = $review->deal;
        $letter = $review->message;
        $view = LetterView::of($deal, collect([$letter]), $letter);
        $items = $view['items']->keyBy('key');
        // Файл — именем, как его прислали («Дк и акт Scania.pdf»), а не именем на диске с дефисами; счёт — «Счёт поставщика».
        $attached = LetterFiles::of($letter);
        $label = function (string $k) use ($items, $attached, $deal, $letter): string {
            $i = $items[$k];
            $sent = ($i['media'] ?? null)
                ? $attached->first(fn ($a) => LetterFiles::existing($deal->offer, $a)?->id === $i['media']->id)?->filename
                : ($i['file'] ?? null);

            return match (true) {
                $k === ManagerView::CONTACT => \App\Offers\ContactPurpose::label($deal, $letter),
                ($i['short'] ?? null) === 'счёт' => 'Счёт поставщика',
                (bool) $sent => (string) $sent,
                default => (string) $i['label'],
            };
        };

        return DiscloseDraft::create([
            'deal_id' => $deal->id, 'message_id' => $letter->id, 'user_id' => $user->id, 'chat_id' => $chatId, 'state' => DiscloseDraft::DRAFT,
            'show' => array_map(fn ($k) => ['key' => $k, 'label' => $label($k)], $view['show']),
            'lines' => $view['lines']->pluck('value')->values()->all(),
            'text' => $view['draft'],
            'step_id' => $view['stepOn'] ? $view['step']?->id : null,
        ]);
    }

    /** Новый текст; номер сотрудника поставщика — ошибкой (`SupplierPhones`), как в окне CRM. */
    public function text(DiscloseDraft $draft, string $text): void
    {
        SupplierPhones::guardText($text, ['text']);
        DiscloseDraft::whereKey($draft->id)->where('state', DiscloseDraft::DRAFT)->update(['text' => mb_substr($text, 0, 5000)]);
        $draft->refresh();
    }

    public function previewed(DiscloseDraft $draft, int $messageId): void
    {
        $draft->update(['preview_id' => $messageId]);
    }

    /** false — черновик уже не открыт (отправлен, отменён, отправляется). */
    public function cancel(DiscloseDraft $draft): bool
    {
        $done = DiscloseDraft::whereKey($draft->id)->where('state', DiscloseDraft::DRAFT)->update(['state' => DiscloseDraft::CANCELLED]) === 1;
        $done && $draft->setAttribute('state', DiscloseDraft::CANCELLED)->syncOriginalAttribute('state');

        return $done;
    }

    /** Состояние — запросом, а не моделью: в памяти оно бывает старым (захват прошёл мимо модели), и `update` его не сохранил бы. */
    private function state(DiscloseDraft $draft, string $state): void
    {
        DiscloseDraft::whereKey($draft->id)->update(['state' => $state]);
        $draft->setAttribute('state', $state)->syncOriginalAttribute('state');
    }

    /**
     * @return array{state: string, moved: bool} `sent` — показано; `gone` — письмо уже разобрали (черновик закрыт); `busy` — уже
     *                                            отправляется. Ошибка (проверка, сбой) — черновик снова открыт, исключение наружу.
     */
    public function send(DiscloseDraft $draft, User $by): array
    {
        if (DiscloseDraft::whereKey($draft->id)->where('state', DiscloseDraft::DRAFT)->update(['state' => DiscloseDraft::SENDING]) !== 1) {
            return ['state' => self::BUSY, 'moved' => false];
        }
        $lock = Cache::lock('disclose-letter:'.$draft->message_id, 60);
        if (! $lock->get()) {
            $this->state($draft, DiscloseDraft::DRAFT);

            return ['state' => self::BUSY, 'moved' => false];
        }
        try {
            $draft->load(['deal.offer', 'deal.buyer', 'letter', 'step']);
            $deal = $draft->deal;
            $letter = $draft->letter;
            if (! $letter || ! $deal?->isActive() || ! ReplyReview::pending()->where('message_id', $letter->id)->exists()) {
                $this->state($draft, DiscloseDraft::CANCELLED);

                return ['state' => self::GONE, 'moved' => false];
            }
            $show = array_column($draft->show ?? [], 'key');
            SetManagerView::guard($show, [], $draft->text, $letter);
            $done = ($this->set)($deal, $by, $show, [], $draft->text, $letter, $draft->step, $draft->lines ?? []);
            $this->state($draft, DiscloseDraft::SENT);

            return ['state' => self::SENT, 'moved' => $done['moved']];
        } catch (Throwable $e) {
            $this->state($draft, DiscloseDraft::DRAFT);
            throw $e;
        } finally {
            $lock->release();
        }
    }
}

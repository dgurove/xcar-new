<?php

namespace App\Offers;

use App\Mail\Message;
use App\Support\FastAttributes;
use App\Users\User;
use App\Workflow\Outcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * «Показать менеджеру» из Telegram (11.12.2026, `Telegram\LetterShow`): что уйдёт менеджеру, пока сотрудник смотрит предпросмотр
 * в боте и правит текст. Начало — то, что окно «Что видит менеджер» ставит само (`LetterView`): `show` — пункты по порядку окна (`key`, `label`), `lines` —
 * строки подписания, `text` — сообщение, `step_id` — шаг, если его галка стоит. `preview_id` — сообщение предпросмотра в чате
 * `chat_id`. `state`: `draft`, `sending`, `sent`, `cancelled`.
 */
#[Fillable(['deal_id', 'message_id', 'user_id', 'show', 'lines', 'text', 'step_id', 'chat_id', 'preview_id', 'state'])]
final class DiscloseDraft extends Model
{
    use FastAttributes;

    public const DRAFT = 'draft';

    /** Отправляется: захвачен одним нажатием (`DiscloseFromTelegram::send`), второе нажатие не уходит. */
    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return ['show' => 'array', 'lines' => 'array'];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function letter(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(Outcome::class, 'step_id');
    }

    public function isOpen(): bool
    {
        return $this->state === self::DRAFT;
    }
}

<?php

namespace App\Chats;

use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Notifications\Notify;
use App\Offers\Deal;
use App\Offers\Handover;
use App\Offers\SupplierInvoice;
use App\Support\Money;
use App\Users\User;
use App\Users\Wording;
use App\Workflow\Asks;
use App\Workflow\Position;
use App\Workflow\Requirement;
use App\Workflow\Track;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Ход менеджера — и сообщением в чате сделки с кнопками шага (10.11.2026, владелец: «пишут в чат, а не кнопку жмут»; «то же
 * сообщение, которое мы отправляем, только кнопки у него сделать», «и для других этапов»): площадка пишет «Привет,
 * подтверждаешь? Берём?» (согласие) или «Привет! Заберите автомобиль, до 24.11», под текстом — кнопки (`x-chat.step-keys`).
 * Одно сообщение на просьбу; ответили — под ним ответ, а не кнопки.
 */
final class StepAsk
{
    /**
     * Сделки, чей вопрос шага придержан (`hold`): id сделки → отложенные просьбы. Память запроса (`scoped`), а не статика: воркер Octane
     * и очередь живут долго, и недошедший до `finally` запрос не должен глушить вопросы сделки до перезапуска.
     */
    public const HELD = 'chats.step-held';

    /** @return \ArrayObject<int, list<int>> */
    private static function held(): \ArrayObject
    {
        return app(self::HELD);
    }

    /** Написать в чат сделки о новой просьбе — после коммита: иначе чат увидит сообщение раньше шага. */
    public static function post(Requirement $requirement): void
    {
        $id = $requirement->id;
        $deal = (int) $requirement->deal_id;
        DB::afterCommit(function () use ($id, $deal) {
            // Придержан (`hold`): показанное этого действия заберёт вопрос себе, не забранный уйдёт после.
            $held = self::held();
            if (isset($held[$deal])) {
                $held[$deal] = [...$held[$deal], $id];

                return;
            }
            self::send($id);
        });
    }

    private static function send(int $id): void
    {
        $r = self::load($id);
        if (! $r || ! self::due($r)) {
            return;
        }
        $deal = $r->deal;
        app(PlatformMessage::class)(app(OpenChat::class)($deal->offer, $deal->buyer, greet: false), self::text($r), $r, media: self::bill($r));
    }

    /**
     * Придержать вопрос шага сделки на время действия, что показывает менеджеру что-то сообщением (ссылка, счёт, письмо поставщика,
     * 11.12.2026): вопрос, открытый внутри (переход шага, ход за счётом), сообщение с показанным заберёт себе (`claim`) — одно событие,
     * одно сообщение. Не забрало — вопрос уходит сразу после, как раньше. Порядку колбэков коммита не доверяем: вложенные транзакции
     * Laravel исполняет раньше внешних.
     *
     * @template T
     *
     * @param  \Closure(): T  $run
     * @return T
     */
    public static function hold(int $dealId, \Closure $run): mixed
    {
        $held = self::held();
        $outer = isset($held[$dealId]);
        $outer || $held[$dealId] = [];
        try {
            return $run();
        } finally {
            if (! $outer) {
                $ids = array_unique($held[$dealId] ?? []);
                unset($held[$dealId]);
                foreach ($ids as $id) {
                    self::send($id);
                }
            }
        }
    }

    private static function load(int $id): ?Requirement
    {
        return Requirement::with(['deal.buyer', 'deal.offer', 'stage.exits'])->find($id);
    }

    /**
     * Спросить ли в чате об этой просьбе: сообщения о ней ещё нет, чат открыт, шаг текущий и просить есть о чём. Одно правило для
     * вопроса отдельно (`post`) и вопроса в сообщении с показанным (`claim`).
     */
    public static function due(Requirement $r): bool
    {
        $deal = $r->deal;
        // Удалённое сообщение не в счёт (11.12.2026): правка показа удаляет сообщение с вопросом, новое должно забрать его снова.
        if ($r->done_at || ! $deal?->buyer || ! $deal->offer || ! $deal->offer->chatOpenFor($deal->buyer)
            || Message::where('requirement_id', $r->id)->whereNull('deleted_at')->exists()) {
            return false;
        }
        // Шаг уже ушёл (счёт закрылся пришедшими деньгами в той же транзакции) или деньги по сделке уже пришли — просить
        // «оплатить» нечего (12.11.2026: пачка счетов по VIN разослала «нужно оплатить» по оплаченным, владелец: «позоришь»).
        $current = Position::where('offer_id', $deal->offer_id)->where('track', Track::Sale)->value('stage_id');
        if (($current && $current !== $r->stage_id) || ($r->stage?->isPayStep() && $deal->credited() > 0)) {
            return false;
        }
        // Просить подписать нечего: наш договор менеджеру ещё не отправлен (27.11.2026, 495181/2026) — попросит «Отправить менеджеру».
        if ($r->stage && $deal->awaitsOurContract($r->stage)) {
            return false;
        }
        // Связаться с владельцем, а контакта у менеджера нет (04.12.2026) — спросит показ контакта (`PassTurnOnContact`).
        if ($r->stage && $deal->awaitsContact($r->stage)) {
            return false;
        }

        return true;
    }

    /**
     * Одно событие — одно сообщение (11.12.2026, владелец: «зачем мы постоянно по два раза одно и то же пишем»): показанное менеджеру
     * в том же действии, что открыло ему ход (ссылка, счёт, контакт, письмо поставщика), уходит одним сообщением с вопросом шага и его
     * кнопками. Забирается только вопрос, придержанный этим действием (`hold`), — старый, о котором не спросили раньше, к чужому
     * показу не липнет. `post` второго тогда не шлёт: у просьбы уже есть сообщение.
     */
    public static function claim(Deal $deal): ?Requirement
    {
        foreach (array_reverse(array_unique(self::held()[$deal->id] ?? [])) as $id) {
            if (($r = self::load($id)) && self::due($r)) {
                return $r;
            }
        }

        return null;
    }

    /** Оплатить страховой — сразу и сам счёт вложением (11.11.2026, владелец). */
    public static function bill(Requirement $r): Collection
    {
        $deal = $r->deal;

        return $r->stage && $deal && $deal->paysSupplierOn($r->stage) ? SupplierInvoice::shown($deal->offer)->take(1) : collect();
    }

    /**
     * Текст сообщения — без «вы» и «ты» (11.11.2026, владелец: «не „Оплатите“, а „Пришёл счёт от страховой“», «не „Привет!“, а
     * „Привет,“»): на согласии — «Привет, берём в работу?» и строкой ниже машина с VIN; оплата страховой — «Привет, пришёл счёт от страховой на 1 593 000 ₽»
     * без срока (счёт — вложением, `post`); остальное — дело словами без обращения (`Wording::neutral`) и срок.
     */
    public static function text(Requirement $r): string
    {
        // Вопрос о согласии — с машиной и VIN (15.11.2026, владелец: «чтобы писался в сообщении менеджеру VIN, а не только
        // вопрос, берёт ли в работу»): менеджер проверяет машину по VIN, прежде чем взять.
        if ($r->stage?->asksConsent()) {
            $offer = $r->deal?->offer;

            return Notify::CONSENT_ASK.($offer ? "\n".$offer->titleWithYear().($offer->vin ? ', VIN '.$offer->vin : '') : '');
        }
        $deal = $r->deal;
        if ($deal && $r->stage && $deal->paysSupplierOn($r->stage)) {
            $sum = $deal->supplierPayment();

            // Без срока оплаты (11.11.2026, владелец): только что пришло и сколько, сам счёт — вложением.
            return 'Привет, пришёл счёт от страховой'.($sum ? ' на '.Money::rub($sum) : '');
        }
        $task = $deal?->managerTask();
        $title = Wording::neutral(Wording::for($deal?->buyer, $task && $task['kind'] === 'ask' ? $task['title'] : $r->title));
        // Контакты владельца, что сотрудник подтвердил шторкой «Поставщик согласовал» (17.11.2026, владелец: «контакты в чате
        // менеджеру отправлять»): строками под делом — только вписанное на шаге, из писем само ничего не идёт.
        $owner = $deal && $r->stage ? Handover::ownerLines($r->stage, Position::where('offer_id', $deal->offer_id)->where('track', Track::Sale)
            ->where('stage_id', $r->stage_id)->value('payload')) : [];

        // Без срока (18.11.2026, владелец: «убери сроки из сообщений в чате, меня всегда с них кринжевало»): само дело.
        return 'Привет, '.$title.($owner ? "\n".implode("\n", $owner) : '');
    }

    /**
     * Просьбы пачки сообщений одним запросом, с тем, что нужно кнопкам (`ManagerAsk`): сделка, этап с исходами, вывоз.
     *
     * @param  iterable<Message>  $messages
     */
    public static function prime(iterable $messages): void
    {
        $messages = collect($messages)->filter(fn (Message $m) => $m->requirement_id && ! $m->relationLoaded('requirement'));
        if ($messages->isEmpty()) {
            return;
        }
        $requirements = Requirement::with(['stage.exits.to', 'deal.offer.positions.stage.exits.to', 'deal.openRequirement.stage.exits.to', 'deal.buyer'])
            ->whereIn('id', $messages->pluck('requirement_id')->unique())->get()->keyBy('id');
        $messages->each(fn (Message $m) => $m->setRelation('requirement', $requirements->get($m->requirement_id)));
    }

    /**
     * Открытая просьба приложить документ по сделке этого чата — под фото и файлами менеджера «Это чек об оплате» (у него)
     * и «Приложить за менеджера» (у сотрудника). Чат сделки — площадки с её менеджером (`Chat::platformWith`).
     */
    public static function documentAsk(Chat $chat): ?Requirement
    {
        if (! $chat->offer_id || ! $chat->user_id || $chat->manager_id) {
            return null;
        }
        $deal = Deal::where('offer_id', $chat->offer_id)->where('buyer_id', $chat->user_id)->live()->latest('id')->first();
        $r = $deal?->openRequirement()->with('stage.exits')->first();

        return $r && $r->asks === Asks::Document ? $r->setRelation('deal', $deal) : null;
    }

    /** Открытая просьба менеджера по сделке этого чата (чип «С кнопками» в CRM). */
    public static function openFor(Chat $chat): ?Requirement
    {
        if (! $chat->offer_id || ! $chat->user_id || $chat->manager_id) {
            return null;
        }

        return Requirement::where('offer_id', $chat->offer_id)->where('user_id', $chat->user_id)->whereNull('done_at')
            ->whereHas('deal', fn ($d) => $d->live())->latest('id')->first();
    }

    /** Что за документ — словами шага: чек об оплате, подписанный договор, иначе документ. */
    public static function documentWord(Requirement $r): string
    {
        return match (true) {
            (bool) preg_match('/договор/iu', $r->stage?->name.' '.$r->title) => 'подписанный договор',
            (bool) $r->stage?->isPayStep() => 'чек об оплате',
            default => 'документ к шагу',
        };
    }

    /** Закрыто системой: ход сделки ушёл сам (вход в шаг, отмена, оплата по выписке, параллельная). Ответ — от площадки. */
    private const SYSTEM = ['stage', 'deal', 'payment', 'parallel', 'system'];

    /**
     * Ответ на закрытую просьбу — кто и что (12.12.2026, владелец: строки «✓ «Связался с владельцем» 24.11» и «✓ Шаг пройден» под
     * вопросом — «я же просил не галочками, а сообщениями от того, кто это сделал»). Одна дверь для ответа сейчас (`answer`) и прежних
     * (`chats:step-answers`). `author` — кто пишет (null — площадка), `staff` — сотрудник «За менеджера», `system` — закрыла система.
     * Менеджер и сотрудник — словами кнопки, система — словами события: «Сделка отменена», «Оплата получена», «Шаг закрыли в CRM».
     * null — молчим: `quiet` (ход уже сказан своим сообщением), нет слов, сотрудника не найти.
     *
     * @return array{author: ?User, text: string, system: bool, staff: bool, media: bool}|null
     */
    public static function reply(Requirement $r): ?array
    {
        $answer = $r->answer ?? [];
        $by = $answer['closed_by'] ?? null;
        if (! $r->done_at || ! empty($answer['quiet'])) {
            return null;
        }
        if (in_array($by, self::SYSTEM, true)) {
            $text = self::systemWords($r, $by, $answer);
            $who = isset($answer['by']) ? User::find($answer['by']) : null;

            return $text === null ? null : ['author' => $who?->canEditDeals() ? $who : null, 'text' => $text, 'system' => true, 'staff' => false, 'media' => false];
        }
        if (! in_array($by, self::ANSWERED_BY, true) || ! $r->user) {
            return null;
        }
        $label = $answer['say'] ?? $answer['label'] ?? $answer['exit'] ?? null;
        if (! is_string($label) || $label === '') {
            return null;
        }
        // Ответы до 19.11.2026 записаны прежней подписью отказа — нынешней (начальник: «Отказываюсь» везде).
        $label = $label === 'Я передумал' ? 'Отказываюсь' : $label;
        // Поля ответа словами («Время подписания: 03.12 14:00») — если слов своих нет.
        if (! isset($answer['say']) && ($fields = array_filter((array) ($answer['fields'] ?? []), fn ($v) => $v !== null && $v !== ''))) {
            $label .= ': '.implode(', ', array_map(fn ($k, $v) => $r->shown((string) $k, $v), array_keys($fields), $fields));
        }
        // «Сотрудник» с номером самого менеджера (`SkipSigningBooking` — город не Москва) — это он сам.
        if ($by === 'staff' && (int) ($answer['by'] ?? 0) !== $r->user_id) {
            $staff = User::find($answer['by'] ?? 0);

            return $staff ? ['author' => $staff, 'text' => 'За менеджера: '.$label, 'system' => false, 'staff' => true, 'media' => false] : null;
        }

        return ['author' => $r->user, 'text' => $label, 'system' => false, 'staff' => false, 'media' => empty($answer['chat'])];
    }

    /** Слова события, которым система закрыла просьбу. */
    private static function systemWords(Requirement $r, string $by, array $answer): ?string
    {
        $deal = $r->deal;

        return match ($by) {
            // Отменили (и отказ, и «Отказ от сделки») — отменена; довели до конца (выдана, гараж) — завершена.
            'deal' => $deal && ! $deal->cancelled_at && $deal->closed_at ? 'Сделка завершена' : 'Сделка отменена',
            // Сделку взял другой менеджер (`TakeParallel::swap`); эта стала главной — её прежние вопросы просто закрыты.
            'parallel' => $deal && $deal->isLive() && ! $deal->parallel ? 'Шаг закрыли в CRM' : 'Сделку взял другой менеджер',
            'payment' => 'Оплата получена',
            'stage' => 'Шаг закрыли в CRM',
            'system' => is_string($answer['exit'] ?? null) && $answer['exit'] !== '' ? $answer['exit'] : 'Шаг закрыли в CRM',
            default => null,
        };
    }

    /** Кто закрыл просьбу так, что это ответ менеджера: сам (пусто, `wish` — назвал время сам) или сотрудник за него. */
    private const ANSWERED_BY = [null, 'wish', 'staff'];

    /**
     * Ответ на шаг — сообщением в чате (03.12.2026, владелец по чату с Арменом: строка «✓ «Беру в работу» 03.12» под вопросом —
     * «люди не понимают, что значит»; вечером: «и когда в сделке нажимают — весь ход сделки в чате»; 12.12.2026 — и закрытое системой,
     * строки с галкой под вопросом нет вовсе). Кто и что — `reply`. Менеджер и сотрудник — `ManagerSays`: вопрос с кнопками в чате есть —
     * ответом с цитатой последнего, нет — просто сообщением; файлы просьбы (подписанный договор, документ об оплате) — вложением, кроме
     * ответа файлом из самого чата (`chat`). Закрыто системой — ответ площадки цитатой вопроса (`systemReply`), только если вопрос в
     * чате был. После коммита: отмена и оплата дописывают сделку в той же транзакции.
     */
    public static function answer(int $requirementId): void
    {
        DB::afterCommit(fn () => self::answerNow($requirementId));
    }

    private static function answerNow(int $requirementId): void
    {
        $r = Requirement::with(['user', 'deal'])->find($requirementId);
        $reply = $r ? self::reply($r) : null;
        if (! $reply) {
            return;
        }
        $quote = self::messagesOf($r->id)->filter(fn (Message $m) => $m->chat && $m->chat->user_id === $r->user_id && ! $m->chat->manager_id && ! $m->deleted_at)
            ->sortByDesc('id')->first();
        if ($quote && self::answerOf($quote)) {
            return;
        }
        if ($reply['system']) {
            $quote && ! ($reply['text'] === 'Оплата получена' && self::paidApart($r)) && self::systemReply($quote, $reply);

            return;
        }
        $offer = $r->offer ?? $r->deal?->offer;
        if (! $offer) {
            return;
        }
        $media = $reply['media'] ? $r->getMedia('files') : [];
        ManagerSays::post($offer, $reply['author'], $reply['text'], $quote, $media, $r->user);
    }

    /**
     * Ответ площадки на вопрос, закрытый системой. Тихо, как ход сделки (`ask = answer`: пуша нет, `Notify::chat`). Оплата по выписке,
     * о которой площадка уже отвечает «Оплата получена: …» на просьбу оплатить (`Needs::PAY`), второй раз не пишется.
     *
     * @param  array{author: ?User, text: string}  $reply
     */
    private static function systemReply(Message $quote, array $reply): void
    {
        $chat = $quote->chat;
        if ($reply['text'] === 'Оплата получена' && Message::where('chat_id', $chat->id)->where('ask', Needs::PAY)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('need_done_at')->orWhere('need_done_at', '>=', now()->subMinutes(2)))->exists()) {
            return;
        }
        $message = DB::transaction(function () use ($chat, $quote, $reply) {
            $chat = Chat::whereKey($chat->id)->lockForUpdate()->firstOrFail();
            if (self::answerOf($quote)) {
                return null;
            }
            $seq = $chat->messages_count + 1;
            $message = $chat->messages()->create(['seq' => $seq, 'author_id' => $reply['author']?->id, 'author_kind' => AuthorKind::Staff,
                'text' => $reply['text'], 'reply_to' => $quote->seq, 'ask' => 'answer']);
            $chat->update(['messages_count' => $seq, 'last_message_at' => now(), 'unread_for_user' => $chat->unread_for_user + 1,
                'unread_for_staff' => 0, 'read_seq_staff' => $seq]);

            return $message;
        });
        $message && \App\Chats\Events\ChatMessagePosted::dispatch($message->load('chat.offer', 'chat.user', 'chat.manager', 'files'));
    }

    /** Шаг закрыла оплата, о которой площадка пишет сама: по ссылке (`Listeners\AnswerPaidLink`) или счёта-договора (`Listeners\SendFeeAct`). */
    private static function paidApart(Requirement $r): bool
    {
        return $r->deal_id && Payment::whereNull('voided_at')->where('updated_at', '>=', now()->subMinutes(2))
            ->whereHas('invoice', fn ($q) => $q->where('deal_id', $r->deal_id))->with('invoice')->get()
            ->contains(fn (Payment $p) => $p->source === PaymentSource::Acquiring || $p->invoice->hasFeeAct());
    }

    /** Сообщение-ответ кнопкой на этот вопрос, если оно есть (`answer`). */
    public static function answerOf(Message $ask): ?Message
    {
        return Message::where('chat_id', $ask->chat_id)->where('ask', 'answer')->where('reply_to', $ask->seq)->first();
    }

    /** @return Collection<int, Message> сообщения с кнопками этой просьбы — перерисовать после ответа */
    public static function messagesOf(int $requirementId): Collection
    {
        return Message::where('requirement_id', $requirementId)->with('chat')->get();
    }
}

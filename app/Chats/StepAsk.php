<?php

namespace App\Chats;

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

    /** Ответ под сообщением, когда просьбу закрыли: кто и что. */
    public static function answered(Requirement $r, bool $forStaff): string
    {
        $by = $r->answer['closed_by'] ?? null;
        $label = $r->answer['label'] ?? $r->answer['exit'] ?? null;
        // Ответы до 19.11.2026 записаны прежней подписью отказа — показываем нынешней (начальник: «Отказываюсь» везде).
        $label = $label === 'Я передумал' ? 'Отказываюсь' : $label;

        return match (true) {
            $by === 'staff' => $forStaff ? 'За менеджера'.($label ? ': «'.$label.'»' : '') : 'Ответили за вас'.($label ? ': «'.Wording::for($r->user, $label).'»' : ''),
            $by === null && $label !== null => $forStaff ? '«'.$label.'»' : Wording::for($r->user, $label),
            default => 'Шаг пройден',
        };
    }

    /** Кто закрыл просьбу так, что это ответ менеджера: сам (пусто, `wish` — назвал время сам) или сотрудник за него. */
    private const ANSWERED_BY = [null, 'wish', 'staff'];

    /**
     * Ответ на шаг — сообщением менеджера в чате (03.12.2026, владелец по чату с Арменом: строка «✓ «Беру в работу» 03.12» под
     * вопросом — «люди не понимают, что значит»; вечером: «и когда в сделке нажимают — весь ход сделки в чате»): `ManagerSays`.
     * Вопрос с кнопками в чате есть — ответом с цитатой последнего, нет — просто сообщением. Слова — `say`, если путь их положил
     * («Подойдёт чт 03.12 в 14:00»), иначе подпись кнопки и ответы полей. Файлы просьбы (подписанный договор, документ об
     * оплате) — вложением, кроме ответа файлом из самого чата (`chat`). Сотрудник за менеджера — от него «За менеджера: …» в чат
     * менеджера. Закрыто системой (стадия, сделка, оплата) — ничего: под вопросом остаётся строка `answered`.
     */
    public static function answer(int $requirementId): void
    {
        $r = Requirement::with('user')->find($requirementId);
        $answer = $r?->answer ?? [];
        $label = $answer['say'] ?? $answer['label'] ?? $answer['exit'] ?? null;
        $by = $answer['closed_by'] ?? null;
        // `quiet` — ход уже сказан своим сообщением (заявка об оплате, `ClaimPayment`).
        if (! $r || ! $r->done_at || ! $r->user || ! empty($answer['quiet']) || ! is_string($label) || $label === '' || ! in_array($by, self::ANSWERED_BY, true)) {
            return;
        }
        // Ответы до 19.11.2026 записаны прежней подписью отказа — нынешней (начальник: «Отказываюсь» везде).
        $label = $label === 'Я передумал' ? 'Отказываюсь' : $label;
        // Поля ответа словами («Время подписания: 03.12 14:00») — если слов своих нет.
        if (! isset($answer['say']) && ($fields = array_filter((array) ($answer['fields'] ?? []), fn ($v) => $v !== null && $v !== ''))) {
            $label .= ': '.implode(', ', array_map(fn ($k, $v) => $r->shown((string) $k, $v), array_keys($fields), $fields));
        }
        // «Сотрудник» с номером самого менеджера (`SkipSigningBooking` — город не Москва) — это он сам.
        $staff = $by === 'staff' && (int) ($answer['by'] ?? 0) !== $r->user_id ? User::find($answer['by'] ?? 0) : null;
        if ($by === 'staff' && (int) ($answer['by'] ?? 0) !== $r->user_id && ! $staff) {
            return;
        }
        $offer = $r->offer ?? $r->deal?->offer;
        if (! $offer) {
            return;
        }
        $quote = self::messagesOf($r->id)->filter(fn (Message $m) => $m->chat && $m->chat->user_id === $r->user_id)->sortByDesc('id')->first();
        if ($quote && self::answerOf($quote)) {
            return;
        }
        $media = ! empty($answer['chat']) || $staff ? [] : $r->getMedia('files');
        ManagerSays::post($offer, $staff ?? $r->user, $staff ? 'За менеджера: '.$label : $label, $quote, $media, $r->user);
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

<?php

namespace App\Offers\Actions;

use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Chats\Events\ChatMessageChanged;
use App\Chats\ManagerSays;
use App\Live\RefreshDeal;
use App\Notifications\PriceTalkAnsweredNotice;
use App\Notifications\PriceTalkNotice;
use App\Offers\Bid;
use App\Offers\Deal;
use App\Offers\Margin;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\PriceTalk;
use App\Support\Money;
use App\Users\Role;
use App\Users\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Новая цена в идущей сделке (28.12.2026, `Offers\PriceTalk`): всё под замком сделки, слова согласованы владельцем.
 *
 * Админ: `open` (без цены — «Какую цену предлагает покупатель?», с ценой — «Предлагаем …»), `counter` («Контрпредложение …»),
 * `keep` («Цена остаётся …», сделка идёт дальше) и `settle` — вместе с деньгами (`DealController::money`). Менеджер: `propose`
 * («Предлагаю …»), `agree` («Согласен»). Только вниз: ниже суммы сделки и не ниже закупочной; менеджеру закупочную не называем —
 * его цену ниже неё админ видит с пометкой и принять не может.
 */
final class TalkPrice
{
    /** Админ открыл: цена не вписана — спросить у менеджера. */
    public function open(Deal $deal, User $by, ?int $price = null): PriceTalk
    {
        abort_unless($by->canManageCrm(), 403);

        return $this->run($deal, function (Deal $deal) use ($by, $price) {
            $this->drop($deal);
            if (PriceTalk::liveFor($deal)) {
                self::fail('Новая цена уже обсуждается');
            }
            if (! PriceTalk::fits($deal)) {
                self::fail('Цену этой сделки уже не поменять');
            }
            $price !== null && $this->ours($deal, $price);
            $talk = PriceTalk::create(['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'user_id' => $deal->buyer_id, 'amount_was' => $deal->salePrice(),
                'state' => $price === null ? PriceTalk::ASKED : PriceTalk::OFFERED, 'price' => $price, 'opened_by' => $by->id, 'moved_at' => now()]);
            $text = $price === null ? 'Какую цену предлагает покупатель?' : 'Предлагаем '.Money::rub($price);
            $this->log($deal, $by, $price === null ? 'Вопрос менеджеру: какую цену предлагает покупатель' : $text);
            $this->platform($talk, $text);
            $this->tellManager($talk);

            return $talk;
        });
    }

    /** Админ ответил своей ценой на цену менеджера. */
    public function counter(PriceTalk $talk, User $by, int $price): PriceTalk
    {
        abort_unless($by->canManageCrm(), 403);

        return $this->on($talk, [PriceTalk::PROPOSED], function (Deal $deal, PriceTalk $talk) use ($by, $price) {
            $this->ours($deal, $price);
            if ($price <= $talk->price) {
                throw ValidationException::withMessages(['price' => 'Выше '.Money::rub($talk->price)]);
            }
            $quote = $talk->keyMessage()?->seq;
            $talk->update(['state' => PriceTalk::OFFERED, 'price' => $price, 'moved_at' => now()]);
            $this->log($deal, $by, 'Контрпредложение '.Money::rub($price));
            $this->platform($talk, 'Контрпредложение '.Money::rub($price), $quote);
            $this->tellManager($talk);
        });
    }

    /** Менеджер назвал цену: ниже суммы сделки, а на нашу — ниже нашей. */
    public function propose(PriceTalk $talk, User $by, int $price): PriceTalk
    {
        abort_unless($by->id === $talk->user_id, 404);

        return $this->on($talk, [PriceTalk::ASKED, PriceTalk::OFFERED], function (Deal $deal, PriceTalk $talk) use ($by, $price) {
            $max = $talk->state === PriceTalk::OFFERED ? $talk->price : $talk->amount_was;
            if ($price < 1 || $price >= $max) {
                throw ValidationException::withMessages(['price' => $price < 1 ? 'Нужна цена' : 'Ниже '.Money::rub($max)]);
            }
            $quote = $talk->keyMessage();
            $talk->update(['state' => PriceTalk::PROPOSED, 'price' => $price, 'manager_price' => $price, 'moved_at' => now()]);
            $this->log($deal, $by, ($by->shortName() ?: 'Менеджер').' предлагает '.Money::rub($price));
            ManagerSays::post($deal->offer, $by, 'Предлагаю '.Money::rub($price), $quote, again: true);
            $this->tellAdmins($talk);
        });
    }

    /** Менеджер согласен на нашу цену: дальше админ делит деньги. */
    public function agree(PriceTalk $talk, User $by): PriceTalk
    {
        abort_unless($by->id === $talk->user_id, 404);

        return $this->on($talk, [PriceTalk::OFFERED], function (Deal $deal, PriceTalk $talk) use ($by) {
            $quote = $talk->keyMessage();
            $talk->update(['state' => PriceTalk::AGREED, 'moved_at' => now()]);
            $this->log($deal, $by, ($by->shortName() ?: 'Менеджер').', согласие на '.Money::rub($talk->price));
            ManagerSays::post($deal->offer, $by, 'Согласен', $quote, again: true);
            $this->tellAdmins($talk);
        });
    }

    /** Прежняя цена остаётся (или вопрос отозвали): сделка идёт как шла. */
    public function keep(PriceTalk $talk, User $by): PriceTalk
    {
        abort_unless($by->canManageCrm(), 403);

        return $this->on($talk, PriceTalk::LIVE, function (Deal $deal, PriceTalk $talk) use ($by) {
            $text = 'Цена остаётся '.Money::rub($talk->amount_was);
            $this->platform($talk, $text, $talk->hisTurn() ? null : $talk->keyMessage()?->seq);
            $talk->update(['state' => PriceTalk::KEPT, 'closed_by' => $by->id, 'closed_at' => now(), 'moved_at' => now()]);
            $this->log($deal, $by, $text);
            $this->tellManager($talk);
        });
    }

    /**
     * Цена, на которой сошлись, — сумма денег сделки (`DealController::money` под замком сделки): его последняя или согласованная,
     * не ниже закупочной. Разговор закрывает `settled` — когда деньги уже сохранены.
     */
    public function settling(Deal $deal, Request $request): PriceTalk
    {
        abort_unless($request->user()->canManageCrm(), 403);
        $talk = PriceTalk::seen($deal, $request);
        if ($talk->hisTurn()) {
            throw ValidationException::withMessages(['stale' => 'Ждём ответа менеджера']);
        }
        if (Margin::below($talk->price, $deal->cost)) {
            throw ValidationException::withMessages(['stale' => 'Не ниже закупочной '.Money::rub((int) $deal->cost)]);
        }

        return $talk;
    }

    /** Деньги сохранены — цена согласована: подтверждение на ту же сумму, итог в чат и «Историю». */
    public function settled(PriceTalk $talk, User $by): void
    {
        $deal = $talk->deal->fresh(['offer']);
        // Подтверждение, по которому сделка, — та же цена, как при переоценке (`ApplyReprice::updateDeal`).
        $deal->bid_id && Bid::whereKey($deal->bid_id)->update(['amount' => $talk->price]);
        $text = 'Цена '.Money::rub($talk->price).' согласована';
        $key = $talk->keyMessage();
        $this->platform($talk, $text, $key?->seq);
        $this->redraw($key?->id);
        $talk->update(['state' => PriceTalk::DONE, 'closed_by' => $by->id, 'closed_at' => now(), 'moved_at' => now()]);
        $this->log($deal, $by, $text);
        $this->tellManager($talk);
        DB::afterCommit(fn () => RefreshDeal::of(Deal::find($deal->id)));
    }

    /** Сделка изменилась другим путём (заплатили, подписали, переоценка, отмена) — запись закрыть, кнопки в чате погасить. */
    public static function sweep(): int
    {
        $n = 0;
        foreach (PriceTalk::open()->with(['deal.offer', 'deal.buyer'])->get()->reject->holds() as $talk) {
            DB::transaction(function () use ($talk, &$n) {
                $deal = Deal::whereKey($talk->deal_id)->lockForUpdate()->first();
                $deal && $n += (new self)->drop($deal);
            });
        }

        return $n;
    }

    /** Прежняя запись сделки, что уже не про неё, — `void`. */
    private function drop(Deal $deal): int
    {
        $stale = PriceTalk::open()->where('deal_id', $deal->id)->get()->reject(fn (PriceTalk $t) => $t->holds($deal));
        foreach ($stale as $talk) {
            $key = $talk->keyMessage();
            $talk->update(['state' => PriceTalk::VOID, 'closed_at' => now()]);
            $this->redraw($key?->id);
        }

        return $stale->count();
    }

    /** Наша цена: ниже суммы сделки и не ниже закупочной. */
    private function ours(Deal $deal, int $price): void
    {
        $error = match (true) {
            $price < 1 => 'Нужна цена',
            Margin::below($price, $deal->cost) => 'Не ниже закупочной '.Money::rub((int) $deal->cost),
            $price >= $deal->salePrice() => 'Ниже '.Money::rub((int) $deal->salePrice()),
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['price' => $error]);
        }
    }

    /**
     * Ответ на живую запись: замок сделки, состояние то, что человек видел (два нажатия разом — второму скажут).
     *
     * @param  list<string>  $states
     * @param  Closure(Deal, PriceTalk): void  $do
     */
    private function on(PriceTalk $talk, array $states, Closure $do): PriceTalk
    {
        $deal = Deal::findOrFail($talk->deal_id);

        return $this->run($deal, function (Deal $deal) use ($talk, $states, $do) {
            $talk = PriceTalk::whereKey($talk->id)->lockForUpdate()->firstOrFail()->setRelation('deal', $deal);
            if (! $talk->holds()) {
                self::fail('Новая цена уже не обсуждается');
            }
            if (! in_array($talk->state, $states, true)) {
                self::fail('На это уже ответили');
            }
            // Кнопки под прежним сообщением гаснут у обоих.
            $key = $talk->keyMessage()?->id;
            $do($deal, $talk);
            $this->redraw($key);

            return $talk;
        });
    }

    /** @param  Closure(Deal): PriceTalk  $do */
    private function run(Deal $deal, Closure $do): PriceTalk
    {
        $talk = DB::transaction(fn () => $do(Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail()->load(['offer', 'buyer'])));
        RefreshDeal::of($deal->fresh());

        return $talk;
    }

    private static function fail(string $text): never
    {
        throw ValidationException::withMessages(['talk' => $text]);
    }

    private function log(Deal $deal, User $by, string $text): void
    {
        $deal->offer->log(OfferEventType::Note, $by, ['text' => $text]);
    }

    /** Сообщение XCAR в чат сделки; `$quote` — номер сообщения, на которое отвечаем. Уведомление — своё (`PriceTalkNotice`). */
    private function platform(PriceTalk $talk, string $text, ?int $quote = null): void
    {
        [$offerId, $userId] = [$talk->offer_id, $talk->user_id];
        DB::afterCommit(function () use ($offerId, $userId, $text, $quote) {
            $offer = Offer::find($offerId);
            $user = User::find($userId);
            if ($offer?->chatOpenFor($user)) {
                app(PlatformMessage::class)(app(OpenChat::class)($offer, $user, greet: false), $text, ask: PriceTalk::ASK, replyTo: $quote);
            }
        });
    }

    /** Пузырь перечитать у обеих сторон — после нового сообщения. */
    private function redraw(?int $id): void
    {
        $id && DB::afterCommit(function () use ($id) {
            $message = \App\Chats\Message::with('chat')->find($id);
            $message && ChatMessageChanged::dispatch($message);
        });
    }

    private function tellManager(PriceTalk $talk): void
    {
        [$id, $state] = [$talk->id, $talk->state];
        DB::afterCommit(function () use ($id, $state) {
            $talk = PriceTalk::with(['offer', 'user', 'deal'])->find($id);
            $talk?->user?->notify(new PriceTalkNotice($talk, $state));
        });
    }

    private function tellAdmins(PriceTalk $talk): void
    {
        [$id, $state] = [$talk->id, $talk->state];
        DB::afterCommit(function () use ($id, $state) {
            $talk = PriceTalk::with(['offer', 'user', 'deal'])->find($id);
            $talk && Notification::send(User::withRole(Role::Admin)->get(), new PriceTalkAnsweredNotice($talk, $state));
        });
    }
}

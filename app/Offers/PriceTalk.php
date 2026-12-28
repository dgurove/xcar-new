<?php

namespace App\Offers;

use App\Billing\FeeState;
use App\Chats\Chat;
use App\Chats\Message;
use App\Support\FastAttributes;
use App\Support\Money;
use App\Support\ShowMemo;
use App\Support\Surface;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Новая цена в идущей сделке (28.12.2026, Андрей по Mercedes E220d: покупатель просит скидку, менеджер уже взял в работу). Открывает
 * только админ и точечно (владелец: «это не массово, а то все скидку будут просить») — «Новая цена сделки…» в «⋯» шапки чата и
 * блока «Продажа»; у менеджера кнопки «попросить» нет нигде. Называют цены по очереди в чате (`x-chat.price-keys`,
 * `chat_messages.ask = price`), вознаграждение и подбор делят один раз, когда приняли (владелец: «каждый раз принимать эти решения
 * время отнимает»), — формой денег сделки (`x-deal.money-sheet` с `talk`, `DealController::money`).
 *
 * Не `RepriceAsk`: отказ там отменяет сделку, а тут цена просто остаётся прежней; шаг, письма и сроки идут как шли.
 *
 * Живая — состояние из `LIVE` и сделка та же (`holds`): заплатили, подписали договор, пришла переоценка, сумму поменяли в «Продаже»,
 * сделку отменили или отдали — кнопки, строка «Продажи», задача и пауза оплаты гаснут сами; запись закрывает `TalkPrice::sweep`.
 */
#[Fillable(['deal_id', 'offer_id', 'user_id', 'state', 'amount_was', 'price', 'manager_price', 'opened_by', 'closed_by', 'moved_at', 'closed_at'])]
class PriceTalk extends Model
{
    use FastAttributes;

    /** Спросили, какую цену предлагает покупатель. */
    public const ASKED = 'asked';

    /** Назвали цену мы. */
    public const OFFERED = 'offered';

    /** Назвал цену менеджер. */
    public const PROPOSED = 'proposed';

    /** Менеджер согласился на нашу — осталось поделить деньги. */
    public const AGREED = 'agreed';

    public const DONE = 'done';

    /** Цена осталась прежней. */
    public const KEPT = 'kept';

    /** Сделка изменилась другим путём. */
    public const VOID = 'void';

    public const LIVE = [self::ASKED, self::OFFERED, self::PROPOSED, self::AGREED];

    public const UNSETTLED = 'Новая цена ещё не согласована';

    /** Отказ «Отправить», пока цена согласована, а деньги не поделены (`settling`). */
    public const MONEY_FIRST = 'Сначала вознаграждение и подбор по новой цене';

    /** Вид сообщения площадки в чате. */
    public const ASK = 'price';

    protected function casts(): array
    {
        return ['amount_was' => 'int', 'price' => 'int', 'manager_price' => 'int', 'moved_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('price_talks.state', self::LIVE);
    }

    public function isOpen(): bool
    {
        return in_array($this->state, self::LIVE, true);
    }

    /** Ход менеджера: назвать цену или ответить на нашу. */
    public function hisTurn(): bool
    {
        return in_array($this->state, [self::ASKED, self::OFFERED], true);
    }

    /** Цена на столе — его или согласованная: админ может принять (не ниже закупочной). */
    public function acceptable(): bool
    {
        return in_array($this->state, [self::PROPOSED, self::AGREED], true) && ! Margin::below($this->price, $this->deal?->cost);
    }

    /**
     * Может ли у сделки быть новая цена. Обычная сделка менеджера идёт, сумма известна и выше закупочной (только вниз: поднять цену —
     * это переоценка), покупатель нам ничего не заплатил, договор с ПРАЙМ или Р.О.С. не подписан, переоценка не ждёт. Платит
     * страховой или собственнику сам — и после подписания, пока подбор не оплачен: скидка только из подбора.
     */
    public static function fits(?Deal $deal): bool
    {
        $offer = $deal?->offer;
        $sum = $deal?->salePrice();
        if (! $offer || $offer->state !== OfferState::Sold || ! $deal->isActive() || $deal->cancelled_at || ! $deal->buyer_id || $deal->isGarage()
            || $deal->isAuction() || $deal->viaSupplier() || $deal->isDirect() || ! $sum || ! $deal->cost || $sum <= (int) $deal->cost) {
            return false;
        }
        // Любые наши деньги, и отметкой или зачётом: их `moneyEditable` пропускает, а сумма уже не наша.
        if ($deal->shownInvoices()->contains(fn ($i) => $i->direction === 'issued' && (float) $i->paid > 0)) {
            return false;
        }
        if ($deal->fee_state === FeeState::PAID || ($deal->contractSigned() && $deal->schemeOf()->paysCar()) || ! $deal->moneyEditable()) {
            return false;
        }

        return ! $offer->garageCar()->exists() && ! Reprice::where('offer_id', $offer->id)->where('state', Reprice::PENDING)->exists()
            && ! RepriceAsk::open()->where('deal_id', $deal->id)->exists();
    }

    /** Открыть новую цену — только админ и пока не открыта другая. */
    public static function allows(?Deal $deal, ?User $user): bool
    {
        return (bool) $user?->canManageCrm() && self::fits($deal) && ! self::liveFor($deal);
    }

    /** Запись ещё про эту сделку: тот же менеджер, та же сумма, условия держатся. */
    public function holds(?Deal $deal = null): bool
    {
        $deal ??= $this->deal;

        return $this->isOpen() && $deal && $deal->buyer_id === $this->user_id && $deal->salePrice() === $this->amount_was && self::fits($deal);
    }

    /** Живая новая цена сделки. На показ — раз на запрос. */
    public static function liveFor(?Deal $deal): ?self
    {
        if (! $deal?->exists) {
            return null;
        }

        return ShowMemo::get('price-talk:'.$deal->id, function () use ($deal) {
            $talk = self::open()->where('deal_id', $deal->id)->latest('id')->first();

            return $talk?->setRelation('deal', $deal)->holds() ? $talk : null;
        });
    }

    /** Живая новая цена этого чата: чат площадки с менеджером сделки по её машине. */
    public static function inChat(?Chat $chat): ?self
    {
        if (! $chat?->offer_id || ! $chat->user_id || $chat->manager_id) {
            return null;
        }
        $deal = $chat->offer?->deal;

        return $deal && $deal->buyer_id === $chat->user_id ? self::liveFor($deal) : null;
    }

    /**
     * Та цена, что человек видел на экране: запись и её цена из формы (`talk`, `seen`). Пока окно было открыто, цену назвали заново
     * или закрыли — отказ словами, а не согласие с чужой ценой.
     */
    public static function seen(Deal $deal, Request $request, bool $price = true): self
    {
        $talk = self::liveFor($deal);
        if (! $talk || $talk->id !== $request->integer('talk')) {
            throw ValidationException::withMessages(['talk' => 'Новая цена уже не обсуждается']);
        }
        if ($price && (int) $talk->price !== $request->integer('seen')) {
            throw ValidationException::withMessages(['talk' => 'Цена уже другая']);
        }

        return $talk;
    }

    /** Куда шлёт админ: у XCAR Chat путь `/work/…` — сайтовый, поэтому свой. */
    public static function url(Deal $deal, string $what = 'price-talk'): string
    {
        return (Surface::current() === Surface::Chat ? '/chats' : '/work').'/deals/'.$deal->id.'/'.$what;
    }

    /** Чат, где об этой цене говорят. */
    public function chat(): ?Chat
    {
        return Chat::where('offer_id', $this->offer_id)->where('user_id', $this->user_id)->whereNull('manager_id')->first();
    }

    /**
     * Последнее сообщение разговора — кнопки только под ним: наше (`ask = price`) или ответ менеджера цитатой на него.
     */
    public function keyMessage(?Chat $chat = null): ?Message
    {
        if (! $chat ??= $this->chat()) {
            return null;
        }

        return ShowMemo::get('price-talk-key:'.$this->id, function () use ($chat) {
            $ours = Message::where('chat_id', $chat->id)->where('ask', self::ASK)->whereNull('deleted_at')
                ->where('created_at', '>=', $this->created_at)->orderByDesc('seq')->first();
            if (! $ours || $this->hisTurn()) {
                return $ours;
            }

            return Message::where('chat_id', $chat->id)->where('ask', 'answer')->where('reply_to', $ours->seq)->whereNull('deleted_at')
                ->orderByDesc('seq')->first() ?? $ours;
        });
    }

    /** Строка «Новая цена» в «Продаже». */
    public function word(): string
    {
        return match ($this->state) {
            self::ASKED => 'ждём менеджера',
            self::OFFERED => Money::rub($this->price).', ждём менеджера',
            self::PROPOSED => 'менеджер предлагает '.Money::rub($this->price),
            default => Money::rub((int) $this->price).' согласована',
        };
    }

    /** Закрыть без новой цены — словами пункта «⋯»: чей ход, такие и слова. */
    public function keepWord(): string
    {
        return match ($this->state) {
            self::ASKED => 'Отозвать вопрос о цене',
            self::OFFERED => 'Отозвать '.Money::rub($this->price),
            default => 'Оставить '.Money::rub($this->amount_was),
        };
    }

    /** Согласована, а деньги не поделены: счёт не отправить, по прежней ссылке не заплатить. */
    public static function settling(?Deal $deal): bool
    {
        return self::liveFor($deal)?->state === self::AGREED;
    }

    /** Переспрос у «Отправить» счёта, ссылки и договора, пока о цене говорят. Null — спрашивать не о чем. */
    public static function sendWarning(?Deal $deal): ?string
    {
        $talk = self::liveFor($deal);

        return $talk && $talk->state !== self::AGREED ? 'Отправить на '.Money::rub($talk->amount_was).'?' : null;
    }

    /** Тот же переспрос атрибутами формы. */
    public static function sendConfirm(?Deal $deal): HtmlString
    {
        $text = self::sendWarning($deal);

        return new HtmlString($text === null ? '' : 'data-turbo-confirm="'.self::UNSETTLED.'" data-turbo-confirm-text="'.e($text).'" data-turbo-confirm-label="Отправить"');
    }
}

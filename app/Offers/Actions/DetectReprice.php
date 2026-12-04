<?php

namespace App\Offers\Actions;

use App\Mail\Actions\LinkThread;
use App\Mail\Extraction\Templates\Template;
use App\Mail\Message;
use App\Notifications\RepriceNotice;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\Pricing;
use App\Offers\Reprice;
use App\Offers\Valuations;
use App\Users\Role;
use App\Users\User;
use Illuminate\Support\Facades\Notification;

/**
 * Переоценка на решение (28.10.2026, владелец: «по такому-то письму такая-то переоценка, с возможностью принять или
 * отменить»). Письмо поставщика ровно об этой машине («Новая стоимость – 433 200 руб.», `Template::newPrice`; «Максимальная
 * ставка 5500000,00» переигровки — `Template::topBid`) по
 * предложению с закупочной заводит ждущую переоценку — сама закупочная не меняется; админам `RepriceNotice`. Тем же
 * `open` пользуется `UpdateOffer`, когда новую закупочную вписали при уже подтвердивших.
 */
final class DetectReprice
{
    /** Состояния, где закупочная ещё что-то решает: черновик, продажа, сделка, гараж. */
    private const LIVE = [OfferState::Draft, OfferState::Gallery, OfferState::Open, OfferState::Sold, OfferState::Garage];

    public function __invoke(Offer $offer, Message $message): ?Reprice
    {
        $prices = self::pricesIn($offer, $message);

        return $prices ? self::open($offer, $prices['floor_price'], 'letter', $message, value: $prices['value'] ?? null) : null;
    }

    /**
     * Новые цены из письма по этой машине, если оно переоценивает её закупочную (и по нему переоценки ещё не было). У
     * «Закупочная от оценочной» (Альфа) сумма — оценочная, и закупочная — от неё по правилу переоценки (`Pricing::rebid`).
     *
     * @return array{floor_price: int, value?: int}|null
     */
    public static function pricesIn(Offer $offer, Message $message): ?array
    {
        if (! $offer->floor_price || ! in_array($offer->state, self::LIVE, true)
            || ! $message->isFromVendor() || ! FillFromLetter::about($offer, $message) || LinkThread::otherCar($offer, $message)
            || Reprice::where('message_id', $message->id)->exists()) {
            return null;
        }
        $text = $message->ownText();
        $amount = Template::newPrice($text);
        // «Цена за Лот» Т-Страхования («Предлагаем принять участие в оценке ТС … Цена за Лот 833 000 р.», 15.11.2026, владелец:
        // «если в письме цена отличается от закупочной — это переоценка, которую сотрудники должны рассмотреть»): цена
        // поставщика как есть. У «Закупочная от оценочной» (Альфа) лота не бывает — там цену несут «новая стоимость» и ставка.
        $amount ??= Pricing::byValue($offer->vendor_id) ? null : Template::lotPrice($text);
        $bid = $amount ? null : Template::topBid($text);
        // У Альфы сумма письма — новая оценочная, закупочная — от неё по правилу переоценки (`Pricing::rebid`: +5 % или
        // 50 000, что меньше), а не по правилу поступления. «Максимальная ставка» переигровки — тоже оценочная (04.11.2026,
        // владелец: «в письме новая оценочная, а не закупочная»); у другого вендора ставка — уровень, выше которого надо дать.
        $prices = match (true) {
            ($amount ?? $bid) !== null && Pricing::byValue($offer->vendor_id) => ['value' => $amount ?? $bid, 'floor_price' => Pricing::rebid($amount ?? $bid)],
            $amount !== null => ['floor_price' => $amount],
            $bid !== null => ['floor_price' => Pricing::rebid($bid)],
            default => null,
        };

        // Оценочная письма старше нынешней (заявка поставщика пришла позже, `Valuations`) — переоценивать нечем.
        if (isset($prices['value']) && Valuations::older($offer, $message->date_at)) {
            return null;
        }

        return $prices && (int) $prices['floor_price'] !== (int) $offer->floor_price ? $prices : null;
    }

    /**
     * Завести ждущую переоценку: та же цена уже ждёт — она и есть; прежняя ждущая с другой ценой уходит (`superseded`).
     * Цена равна нынешней закупочной — переоценивать нечего.
     */
    public static function open(Offer $offer, int $price, string $source, ?Message $message = null, ?User $by = null, ?int $value = null): ?Reprice
    {
        if ($price === (int) $offer->floor_price) {
            return null;
        }
        $pending = $offer->pendingReprice()->first();
        if ($pending && $pending->to_price === $price) {
            return $pending;
        }
        if ($pending) {
            $pending->update(['state' => Reprice::SUPERSEDED]);
            $offer->log(OfferEventType::Reprice, $by, ['reprice' => $pending->id, 'state' => Reprice::SUPERSEDED, 'from' => $pending->from_price, 'to' => $pending->to_price]);
        }
        // `asked_price` — просьба поставщика как есть: «Принять…» другой суммой перезапишет `to_price` (24.11.2026).
        $reprice = $offer->reprices()->create(['from_price' => $offer->floor_price, 'to_price' => $price, 'asked_price' => $price, 'value' => $value, 'source' => $source,
            'message_id' => $message?->id, 'created_by' => $by?->id, 'state' => Reprice::PENDING]);
        $reprice->setRelation('offer', $offer)->setRelation('message', $message);
        $offer->log(OfferEventType::Reprice, $by, ['reprice' => $reprice->id, 'state' => Reprice::PENDING, 'from' => $reprice->from_price,
            'to' => $price, 'source' => $source, ...($message ? ['letter' => $message->id] : [])]);
        // Письмо, что завело переоценку, разбирают ею, а не «Прочитать ответ поставщика» (`OnInsurerReply::queue`). В разбор оно
        // успевает встать раньше, чем заведена переоценка (17.11.2026, Audi RS 6 Сергея: висело «Поставщик ответил»), — снимаем.
        if ($message) {
            \App\Offers\ReplyReview::where('message_id', $message->id)->where('state', \App\Offers\ReplyReview::PENDING)
                ->update(['state' => \App\Offers\ReplyReview::DONE, 'done_at' => now()]);
        }
        // Админ вписал закупочную в редакторе — шторка открывается у него следующей же отрисовкой карточки (одной меткой,
        // а не «создано недавно»: живое перечитывание открывало бы её снова). Всё остальное — письмо, модератор, парковка,
        // «Оценить из текста», Мигторг — админам уведомлением: иначе правка молча не применится, и никто не узнает.
        // «Закупочную как в договоре» (`TakeContractCost`) применяет её тут же — ни шторки, ни уведомления.
        $byEditor = $by?->canManageCrm() && in_array($source, ['manual', 'contract'], true);
        if ($byEditor && $source === 'manual' && app()->bound('session') && request()->hasSession()) {
            session()->flash('reprice-open', $reprice->id);
        }
        if (! $byEditor) {
            Notification::send(User::withRole(Role::Admin)->get(), new RepriceNotice($reprice));
        }

        return $reprice;
    }
}

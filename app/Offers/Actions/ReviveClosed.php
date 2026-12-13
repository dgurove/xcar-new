<?php

namespace App\Offers\Actions;

use App\Mail\Direction;
use App\Mail\Extraction\Intent;
use App\Mail\Message;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Park\Actions\AutoSale;
use App\Park\City;
use App\Park\Request;
use App\Park\RequestState;
use App\Park\RequestType;
use App\Support\Nav;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Письмо поставщика возвращает машину из «Без подтверждений» в «Без продажной цены» (18.11.2026, владелец по AUT-26-1013306:
 * приём закрылся без подтверждений, через 9 дней Т-Страхование прислало «Предлагаем принять участие в оценке ТС» — письмо легло к
 * машине, а она лежала в «Без подтверждений», и его никто не увидел; «любое новое письмо по тачке должно её воскрешать»).
 * Цена продажи снимается (было → стало в «Истории»), метка закрытого приёма гаснет, во вкладку — сейчас: машина первой в
 * «Без продажной цены». Что было — событие `Revived` (цена, показ с по, сколько подтверждений, письмо): строкой у «Цен»
 * (`Offer::revival`). Возвращает только входящее письмо поставщика (или пересылка сотрудника) позже закрытия приёма.
 *
 * **Заявка на приём — так же** (09.12.2026, владелец по Zeekr 0830/046/01121/26: заявка пришла, пока машина была в продаже, приём
 * закрылся без подтверждений, и машина со стоянки 12 дней лежала в «Без подтверждений»; «терять нельзя ни в коем случае машины,
 * которые на парковку поступают»): ТС «Сразу в продажу» у нас (`AutoSale::parked`), заявка на приём пришла позже последнего показа
 * (`intakeOf`). Будят: заявка (`AutoSale`), закрытие приёма (`ReturnClosedToRated`) и сторож `park:tick` (`sleeping`). Выставили
 * снова — показ позже заявки, второй раз она не будит.
 */
final class ReviveClosed
{
    public function __construct(private UpdateOffer $update) {}

    /** Новое письмо по машине (`OnMessage`). */
    public static function onLetter(Offer $offer, Message $message): void
    {
        if (self::wakes($offer, $message)) {
            app(self::class)($offer, $message);
        }
    }

    /** Будит ли это письмо машину. */
    public static function wakes(Offer $offer, Message $message): bool
    {
        // Интерес поставщику без сделки (`VendorInterest`): его ответ — «Поставщик ответил» в «Есть подтверждения», не «цена продажи».
        return ReturnToSale::unsold($offer) && ! $offer->vendor_interest_at && $message->direction === Direction::In
            && ($message->isFromVendor() || $message->isForwardedByStaff()) && ! Intent::silent($message->intent)
            && $message->date_at && $message->date_at->gt($offer->intake_closed_at);
    }

    /** Машина в «Без подтверждений», а заявка на приём пришла после показа — вернуть. Возвращает машину, если вернули. */
    public static function onIntake(Offer $offer): ?Offer
    {
        $request = self::intakeOf($offer);
        if (! $request) {
            return null;
        }
        try {
            return app(self::class)($offer, $request);
        } catch (Throwable $e) {
            Log::warning('offers: заявка на приём не вернула машину из «Без подтверждений»', ['offer' => $offer->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Заявка на приём, что будит машину: ТС у нас «Сразу в продажу», заявка не отменена и пришла позже последнего показа. */
    public static function intakeOf(Offer $offer): ?Request
    {
        if (! ReturnToSale::unsold($offer) || ! $offer->published_at || ! $offer->car_id) {
            return null;
        }

        return Request::withoutGlobalScope(City::SCOPE)->where('type', RequestType::Intake)->where('state', '<>', RequestState::Cancelled)
            ->where('park_requests.created_at', '>', $offer->published_at)
            ->whereHas('vehicle', fn ($v) => AutoSale::parked($v->withoutGlobalScope(City::SCOPE))->where('park_vehicles.car_id', $offer->car_id))
            ->reorder()->orderBy('park_requests.created_at')->first();
    }

    /**
     * Машины в «Без подтверждений» с заявкой на приём позже показа и не раньше `$since` — сторожу (`AutoSale::sweep`) и разовой
     * `offers:revive-parked`. Остальное (ТС у нас, вендор, выдача) проверяет `intakeOf` у каждой.
     */
    public static function sleeping(CarbonInterface $since): Builder
    {
        return Offer::where('state', OfferState::Draft)->whereNotNull('intake_closed_at')->whereNotNull('published_at')
            ->where('floor_price', '>', 0)->whereNull('slot_at')->whereNull('auction_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('park_requests as r')->join('park_vehicles as v', 'v.id', '=', 'r.vehicle_id')
                ->whereColumn('v.car_id', 'offers.car_id')->where('r.type', RequestType::Intake->value)->where('r.state', '<>', RequestState::Cancelled->value)
                ->whereColumn('r.created_at', '>', 'offers.published_at')->where('r.created_at', '>=', $since))
            ->orderBy('id');
    }

    public function __invoke(Offer $offer, Message|Request $cause): ?Offer
    {
        $intake = $cause instanceof Request;
        $offer = DB::transaction(function () use ($offer, $cause, $intake) {
            $offer = Offer::lockForUpdate()->find($offer->id);
            if (! $offer || ! ReturnToSale::unsold($offer)) {
                return null; // другое письмо уже вернуло или машину успели тронуть
            }
            // Заявка до последнего показа — машину уже выставляли с ней (под замком: показ мог смениться).
            if ($intake && ! ($offer->published_at && $cause->created_at->gt($offer->published_at))) {
                return null;
            }
            $asking = (int) $offer->asking_price;
            $closed = $offer->intake_closed_at;
            $shown = $offer->published_at;
            // Подтверждения последнего показа — в любом состоянии (отозванные и отклонённые тоже были).
            $bids = $offer->bids()->when($shown, fn ($b, $at) => $b->where('created_at', '>=', $at))->count();
            $letter = $intake ? $cause->letter_id : $cause->id;
            if ($asking) {
                $why = $intake ? ['why' => 'Заявка на приём после показа', 'intake' => $cause->id] : ['why' => 'Письмо поставщика после закрытия приёма', 'letter' => $cause->id];
                $offer = ($this->update)($offer, ['asking_price' => null], null, $why);
            }
            DB::table('offers')->where('id', $offer->id)->update(['intake_closed_at' => null, 'tab_at' => now(), 'tab_by' => null]);
            $offer->log(OfferEventType::Revived, null, array_filter([
                'asking' => $asking, 'bids' => $bids, 'shown_at' => $shown?->toIso8601String(), 'closed_at' => $closed?->toIso8601String(),
                'letter' => $letter, 'intake' => $intake ? $cause->id : null, 'intake_at' => $intake ? $cause->created_at->toIso8601String() : null,
            ], fn ($v) => $v !== null));

            return $offer->refresh();
        });
        Nav::forgetStaffCounts();

        return $offer;
    }
}

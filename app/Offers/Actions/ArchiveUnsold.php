<?php

namespace App\Offers\Actions;

use App\Http\Admin\OfferController;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * «Без подтверждений» сами уходят в архив (27.12.2026, владелец: «14 дней, но если по ней пришло письмо, пусть обязательно достаётся из
 * архива»; вкладку «держат пустой», а в ней стояло 590 машин): 14 дней с конца приёма и столько же без писем по машине, наших и
 * поставщика. Поставщику не пишем, людям тоже; строка — в «Истории». Вернёт письмо или заявка на приём (`ReviveClosed`,
 * `offers.unsold_closed_at`). Не трогаем то, что терять нельзя: ТС на нашей парковке или едет к нам, вывоз от владельца, вендор, чьи
 * машины вывозим все (`pickup_on_arrival`), живой срок обязывающего (`binding_until`: поставщик держит цену, а в архиве тревоги о сроке
 * нет), свежий интерес менеджера и открытую оценку. Интерес поставщику и подтверждение за менеджера — это уже «Есть подтверждения». Раз в сутки
 * — `offers:archive-unsold`.
 */
final class ArchiveUnsold
{
    public const DAYS = 14;

    public function __construct(private ChangeOfferState $change) {}

    /** Кого пора убрать. */
    public static function due(): Builder
    {
        $edge = now()->subDays(self::DAYS);

        return OfferController::scopeFor('done', Offer::query())->where('offers.intake_closed_at', '<=', $edge)->whereNull('offers.auction_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mail_messages as m')->join('mail_threads as t', 't.id', '=', 'm.thread_id')
                ->whereColumn('t.offer_id', 'offers.id')->where('m.date_at', '>', $edge))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('park_vehicles as v')->whereColumn('v.car_id', 'offers.car_id')->whereIn('v.state', ['expected', 'stored']))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('transports as tr')->whereColumn('tr.car_id', 'offers.car_id')->where('tr.state', '<>', 'cancelled'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('vendors as pv')->whereColumn('pv.id', 'offers.vendor_id')->where('pv.pickup_on_arrival', true))
            ->where(fn ($q) => $q->whereNull('offers.binding_until')->orWhere('offers.binding_until', '<=', now()))
            ->whereDoesntHave('interests', fn ($q) => $q->where('interests.created_at', '>', $edge))
            ->whereDoesntHave('estimates', fn ($q) => $q->open());
    }

    public function __invoke(int $limit = 500): int
    {
        $n = 0;
        foreach (self::due()->orderBy('offers.intake_closed_at')->limit($limit)->pluck('offers.id') as $id) {
            try {
                $n += (int) DB::transaction(function () use ($id) {
                    // Под замком и заново: пока шёл список, письмо могло вернуть машину.
                    $offer = Offer::whereKey($id)->lockForUpdate()->first();
                    if (! $offer || ! self::due()->whereKey($id)->exists()) {
                        return false;
                    }
                    $offer = ($this->change)($offer, OfferState::Archived, null);
                    $offer->log(OfferEventType::Note, null, ['text' => 'В архив: '.self::DAYS.' дней без подтверждений и писем']);

                    return true;
                });
            } catch (Throwable $e) {
                Log::warning('offers: «Без подтверждений» не ушла в архив', ['offer' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }
}

<?php

namespace App\Media;

use App\Cars\Car;
use App\Offers\Estimate;
use App\Offers\EstimateState;
use App\Users\User;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Кому кадр без водяного знака (24.11.2026, владелец: «вотермарки — для менеджеров, пока они оценку не дадут; как только оценку
 * менеджер дал, для него знак снимается; зачем они в админке»). Знак впечён в сам файл (`StampPhoto`) и держится, пока хоть один
 * оценивает (`EstimateLock`) или стоит «Запретить шеринг»; чистая копия — на закрытом диске, раздаёт её `CleanPhotoController`.
 * - сотрудник (админ, модератор) — всегда;
 * - менеджер — когда сам по этой машине уже ответил (оценил, отказался) и сейчас не оценивает, а ручного «Запретить шеринг» нет;
 * - остальные — кадр со знаком, как есть.
 */
final class CleanFor
{
    public static function allows(?User $user, Media $media): bool
    {
        if (! $user || ! $media->getCustomProperty('watermarked', false)) {
            return false;
        }
        if ($user->isStaff()) {
            return true;
        }
        if (! $user->isManager() || $media->model_type !== (new Car)->getMorphClass()) {
            return false;
        }

        return self::answered((int) $media->model_id, (int) $user->id);
    }

    /**
     * Ответил по машине и сейчас не оценивает. Все оценки менеджера с машинами — одной выборкой на запрос (07.12.2026: лента
     * спрашивала по два запроса на каждую машину, 39 машин — 78 запросов; оценок у самого занятого менеджера ~600 строк).
     */
    private static function answered(int $carId, int $userId): bool
    {
        return self::answeredCars($userId)[$carId] ?? false;
    }

    /** @return array<int, bool> car_id => ответил и не оценивает, а «Запретить шеринг» не стоит */
    private static function answeredCars(int $userId): array
    {
        return once(function () use ($userId) {
            $cars = [];
            Estimate::query()->join('offers', 'offers.id', '=', 'offer_estimates.offer_id')
                ->where('offer_estimates.user_id', $userId)->whereNotNull('offers.car_id')
                ->toBase()->get(['offers.car_id', 'offers.share_locked', 'offer_estimates.state'])
                ->each(function ($row) use (&$cars) {
                    $car = (int) $row->car_id;
                    $ok = ! $row->share_locked && $row->state !== EstimateState::Asked->value;
                    $cars[$car] = ($cars[$car] ?? true) && $ok;
                });

            return $cars;
        });
    }
}

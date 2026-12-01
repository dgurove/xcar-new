<?php

namespace App\Offers\Debts\Actions;

use App\Live\Publisher;
use App\Live\Topics;
use App\Offers\Deal;
use App\Offers\Debts\Debt;
use App\Offers\Debts\DebtFreeze;
use App\Offers\Debts\Freezes;
use App\Offers\Debts\ManagerDebts;
use App\Offers\OfferEventType;
use App\Users\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Заморозить доступ менеджера за долг по сделке (01.12.2026, владелец: голубая кнопка «Заморозить доступ» в шаге «Ждём менеджера»
 * и на его странице — галками по нескольким сделкам; видят только админы). Только по живому долгу (`ManagerDebts`), не админу; на
 * сделку и вид ожидания — одна заморозка (поставил другой админ — видно кто). В «Историю» машины; менеджеру лёд — сразу (Mercure).
 */
final class FreezeAccess
{
    public function __construct(private Publisher $publish) {}

    public function __invoke(Deal $deal, string $key, User $by): DebtFreeze
    {
        return $this->many([[$deal, $key]], $by)[0];
    }

    /**
     * @param  list<array{0: Deal, 1: string}>  $picks  сделка и вид долга
     * @return list<DebtFreeze>
     */
    public function many(array $picks, User $by): array
    {
        abort_unless($by->isAdmin(), 403);
        $managers = [];
        // Все галки шторки — одной транзакцией: одна не вышла — не заморожено ничего, ошибка словами.
        $made = DB::transaction(function () use ($picks, $by, &$managers) {
            $made = [];
            foreach ($picks as [$deal, $key]) {
                $manager = $deal->buyer;
                if (! $manager || $manager->isAdmin() || $manager->isStaff()) {
                    throw ValidationException::withMessages(['freeze' => 'Сотрудника заморозить нельзя']);
                }
                Deal::whereKey($deal->id)->lockForUpdate()->first();
                $deal->loadMissing(ManagerDebts::WITH);
                $debt = ManagerDebts::find($deal, $key);
                if (! $debt) {
                    throw ValidationException::withMessages(['freeze' => $deal->offer?->titleWithYear().': менеджера уже не ждём']);
                }
                if ($was = DebtFreeze::open()->where('deal_id', $deal->id)->where('key', $debt->key)->with('author')->first()) {
                    throw ValidationException::withMessages(['freeze' => $deal->offer?->titleWithYear().': уже заморожено, '.($was->author?->shortName() ?? 'админ').' '.$was->frozen_at->format('d.m H:i')]);
                }
                try {
                    $freeze = DB::transaction(fn () => DebtFreeze::create(['manager_id' => $manager->id, 'deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'key' => $debt->key,
                        'anchor' => $debt->anchor, 'task' => mb_substr($debt->task, 0, 200), 'waiting_since' => $debt->since, 'frozen_by' => $by->id, 'frozen_at' => now()]));
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['freeze' => $deal->offer?->titleWithYear().': уже заморожено']);
                }
                $deal->offer?->log(OfferEventType::Freeze, $by, ['do' => 'frozen', 'manager' => $manager->id, 'task' => $freeze->task, 'freeze' => $freeze->id]);
                $made[] = $freeze;
                $managers[$manager->id] = true;
            }

            return $made;
        });
        Freezes::forget();
        foreach (array_keys($managers) as $id) {
            DB::afterCommit(fn () => rescue(fn () => $this->publish->refresh(Topics::user($id), self::PATHS), report: false));
        }

        return $made;
    }

    /** Страницы менеджера, где виден лёд: перечитать сразу. */
    public const PATHS = ['/offers', '/deals', '/gallery', '/'];

    /** Вид долга по ключу формы (`deal:key`). */
    public static function parsePick(string $pick): ?array
    {
        [$deal, $key] = array_pad(explode(':', $pick, 2), 2, '');

        return ctype_digit($deal) && in_array($key, [Debt::STEP, Debt::FEE, Debt::CAR, Debt::ORIGINALS], true) ? [(int) $deal, $key] : null;
    }
}

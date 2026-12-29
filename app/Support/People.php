<?php

namespace App\Support;

use App\Logistics\Client;
use App\Logistics\Depot;
use App\Logistics\Transport;
use App\Users\Role;
use App\Users\User;
use Illuminate\Support\Collection;

/**
 * Строки выбора человека (`x-people.pick`, 18.10.2026): одна форма для покупателя менеджера, исполнителя логиста,
 * логиста и водителя, заказчика логиста — аватар, имя и подпись по смыслу места (у исполнителя — город и сколько у него
 * в работе: логисту видно, кто свободен; у покупателя — телефон или почта).
 *
 * @phpstan-type Row array{id: int|string, name: string, sub: ?string, user: ?User}
 */
final class People
{
    /** @return Row */
    public static function row(User|Client|Depot $p, ?string $sub = null): array
    {
        // Стоянка логиста: город и адрес, сколько машин стоит.
        if ($p instanceof Depot) {
            return ['id' => $p->id, 'name' => $p->name, 'sub' => $sub ?? (implode(', ', array_filter([$p->settlement?->name, $p->address,
                ($n = (int) ($p->waiting_count ?? 0)) ? 'стоит '.$n : null])) ?: null), 'user' => null];
        }
        if ($p instanceof Client) {
            return ['id' => $p->id, 'name' => $p->name, 'sub' => $sub ?? (implode(', ', array_filter([$p->contact_name, $p->phone ? Phone::format($p->phone) : null])) ?: null), 'user' => null];
        }
        $sub ??= match (true) {
            $p->isContractor() => implode(', ', array_filter([$p->logistics_city, ($busy = (int) ($p->busy ?? 0)) ? 'в работе '.$busy : 'без вывозов'])),
            default => $p->phone ? Phone::format($p->phone) : $p->email,
        };

        return ['id' => $p->id, 'name' => $p->name, 'sub' => $sub ?: null, 'user' => $p];
    }

    /**
     * Все менеджеры строками — «Кому» в «Отдать», «За менеджера», «+ Интерес» (22.10.2026: справочник `/reference/managers`
     * отдавал первых двадцать по имени, и Сахиба в выпадающем списке не было). Раз на запрос: на странице таких шторок несколько.
     */
    public static function managers(): Collection
    {
        return once(fn () => self::rows(User::withRole(Role::Manager)->where('is_demo', false)->whereNull('rejected_at')
            ->with(User::withAvatar())->orderBy('name')->get()));
    }

    /**
     * Покупатели менеджера (с контрагентом и аватаром) — раз на запрос: на странице сделки их брали три-четыре шторки
     * своими одинаковыми запросами (11.11.2026).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, User>
     */
    public static function buyersOf(User $manager): \Illuminate\Database\Eloquent\Collection
    {
        return once(fn () => $manager->buyers()->with(['party.media', ...User::withAvatar()])->orderBy('name')->get());
    }

    /**
     * Кто покупатель по ДКП — строки выбора (сделка менеджера на сайте и админом в CRM, `x-deal.contract` / `cabinet.deals.contract`):
     * сам менеджер первой строкой (`id` — `me`), дальше его покупатели с тем, есть ли данные для договора.
     *
     * @return Collection<int, Row>
     */
    public static function contractBuyers(User $manager, string $self, string $selfMissing, string $selfReady = 'данные для договора есть'): Collection
    {
        $other = $manager->partyOtherName();
        $selfSub = ($manager->party?->readyAsBuyer() ? $selfReady : $selfMissing).($other ? ', по данным: '.$other : '');

        return collect([['id' => 'me'] + ['name' => $self] + self::row($manager, $selfSub)])
            // Заготовка без данных («Новый покупатель», 18.11.2026) — видом лица, а не этим именем.
            ->concat(self::buyersOf($manager)->map(fn (User $b) => ['name' => $b->buyerLabel()] + self::row($b, $b->party?->readyAsBuyer() ? 'данные для договора есть'
                : ($b->phone ? Phone::format($b->phone) : 'данных для договора нет'))));
    }

    /** Покупатели с гаражом по тумблеру — «Отдать → В гараж → Покупателю»; подпись — супер-покупатель или чей покупатель. */
    public static function garageBuyers(): Collection
    {
        return once(fn () => User::garageBuyers()->with(['manager:id,name', ...User::withAvatar()])->orderBy('name')->get()
            ->map(fn (User $u) => self::row($u, $u->isSuperBuyer() ? 'супер-покупатель' : ($u->manager ? 'покупатель '.$u->manager->shortName() : 'покупатель')))
            ->values());
    }

    /** @return Collection<int, Row> */
    /**
     * Где поправить человека из строки выбора (16.11.2026, владелец: «в списке при выборе покупателя его никак нельзя
     * отредактировать — карандашик, чтобы сразу проваливаться»): в CRM — карточка человека, на сайте менеджеру — его
     * покупатель или свой профиль. Чужой — без карандаша.
     */
    public static function editUrl(User $person, ?User $viewer = null): ?string
    {
        $viewer ??= auth()->user();
        if (! $viewer) {
            return null;
        }
        if (\App\Support\Surface::current() === \App\Support\Surface::Crm) {
            return $viewer->canManageCrm() ? '/settings/users/'.$person->id : null;
        }

        return match (true) {
            $person->id === $viewer->id => '/account',
            $person->manager_id === $viewer->id => '/buyers/'.$person->id,
            default => null,
        };
    }

    /**
     * «Кому» в «Отдать» и «Передать» — менеджеры и покупатели с гаражом одним списком, группами (25.11.2026, владелец: «есть
     * покупатели с включённым гаражом, так что им тоже можно отдавать»; сотрудник искал Ананьева в шторке «Менеджер», а
     * покупатели жили отдельным сегментом «Покупателю»). `holder` — вид строки, по нему форма ставит `whom` и свои поля.
     * `$buyers` — причина, по которой покупателю здесь нельзя (строки серым, не выбираются), `true` — можно, `false` — нет групп.
     *
     * @return Collection<int, Row>
     */
    public static function holders(bool|string $buyers = true, ?string $buyerNote = null): Collection
    {
        $managers = self::managers()->map(fn ($r) => $r + ['group' => 'Менеджеры', 'holder' => 'manager']);
        if ($buyers === false) {
            return $managers->values();
        }
        $rows = self::garageBuyers()->map(fn ($r) => array_merge($r, ['group' => 'Покупатели с гаражом', 'holder' => 'buyer'],
            is_string($buyers) ? ['sub' => $buyers, 'disabled' => true] : ($buyerNote ? ['sub' => $buyerNote.', '.$r['sub']] : [])));

        return $managers->concat($rows)->values();
    }

    /**
     * Кто отметил интерес к машине — первой группой «Интересовались» (13.12.2026, `VendorInterest`: поставщик ответил на интерес —
     * «Отдать менеджеру…»); остальные строки как были.
     *
     * @return Collection<int, Row>
     */
    public static function interestedFirst(Collection $rows, \App\Offers\Offer $offer): Collection
    {
        $ids = $offer->interests()->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        if (! $ids) {
            return $rows;
        }
        [$first, $rest] = $rows->partition(fn ($r) => in_array((string) $r['id'], $ids, true) && ($r['holder'] ?? null) !== 'buyer');

        return $first->map(fn ($r) => ['group' => 'Интересовались'] + $r)->concat($rest)->values();
    }

    /**
     * «Чей интерес» в шторке «Интерес» (05.12.2026, владелец: «интерес может быть не только за менеджера, но и за покупателя»):
     * первой строкой «Вы» (`id` — `me`), дальше «Менеджеры» и «Покупатели» с доступом (они видят галерею), у покупателя — чей он.
     *
     * @return Collection<int, Row>
     */
    public static function interested(User $me): Collection
    {
        return once(function () use ($me) {
            $buyers = User::withRole(Role::Buyer)->withBuyerAccess()->where('is_demo', false)->whereNull('rejected_at')
                ->with(['manager:id,name', ...User::withAvatar()])->orderBy('name')->get();

            return collect([['id' => 'me', 'name' => 'Вы', 'sub' => $me->name] + self::row($me)])
                ->concat(self::managers()->reject(fn ($r) => $r['id'] === $me->id)->map(fn ($r) => $r + ['group' => 'Менеджеры']))
                ->concat($buyers->map(fn (User $u) => self::row($u, $u->manager ? 'покупатель '.$u->manager->shortName() : 'покупатель') + ['group' => 'Покупатели']))
                ->values();
        });
    }

    public static function rows(iterable $people): Collection
    {
        return collect($people)->map(fn ($p) => self::row($p))->values();
    }

    /**
     * Исполнители логиста с числом открытых вывозов (`busy`). Самого логиста нет (18.10.2026, владелец: логист только
     * распределяет; за исполнителя шаг он отмечает «за него»).
     */
    public static function contractorsOf(User $logist): Collection
    {
        return self::rows(User::contractorsFor($logist)->where('logist_id', $logist->id)->whereNull('rejected_at')->orderBy('name')
            ->select('users.*')->addSelect(['busy' => Transport::open()->selectRaw('count(*)')->whereColumn('transports.executor_id', 'users.id')])->get());
    }

    /** Стоянки логиста строками (`x-people.pick` вид `depot`): свои, не в архиве, где сейчас стоят машины — сверху. */
    public static function depotsOf(?User $logist): Collection
    {
        return $logist ? self::rows(Depot::of($logist)->whereNull('archived_at')->with('settlement')->withWaiting()->orderByDesc('waiting_count')->orderBy('name')->get()) : collect();
    }
}

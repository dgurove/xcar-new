<?php

namespace App\Tasks;

use App\Offers\Deal;
use App\Users\Role;
use App\Users\User;
use App\Workflow\Stage;

/**
 * Кто делает задачу — одна дверь (13.12.2026, владелец: «непонятно кому»; ничьих задач нет): передано руками → машина закреплена
 * («И следующие по этой машине», `TaskPin`) → «Кто что делает» по виду и поставщику (`TaskOwner`) → исполнитель этапа (`performer_ids`
 * в редакторе маршрута) → «Всё нераспределённое» (Андрей). Только живые сотрудники (админ, модератор). Собирается раз на сверку.
 *
 * Ответственный один (27.12.2026, владелец: «один ответственный»): у задачи на двоих каждый ждал другого — по «Лиза и Алина» Алина
 * закрыла 86, Лиза одну, письмо «на всех четверых» висело десять дней. Несколько в строке — берётся первый.
 */
final class Owners
{
    /** @var array<int, true> */
    private array $staff;

    /** @var array<int, list<int>> машина → закреплённые люди */
    private array $pins;

    /** @var array<int, list<int>> этап → исполнители */
    private array $performers;

    /** @var \Illuminate\Support\Collection<int, TaskOwner> */
    private \Illuminate\Support\Collection $rows;

    /** Вендор Каркаде — его дела у того, кто ведёт закупки. */
    private ?int $carcade;

    public function __construct()
    {
        $this->staff = array_fill_keys(self::staffIds(), true);
        $this->rows = TaskOwner::rows();
        $this->carcade = \App\Http\Admin\OfferController::carcadeId();
        $this->pins = TaskPin::query()->whereIn('deal_id', Deal::active()->select('id'))->get()
            ->mapWithKeys(fn (TaskPin $p) => [$p->offer_id => $this->alive($p->user_ids ?? [])])->filter()->all();
        $this->performers = Stage::query()->whereNotNull('performer_ids')->pluck('performer_ids', 'id')
            ->map(fn ($ids) => $this->alive(is_string($ids) ? (json_decode($ids, true) ?: []) : (array) $ids))->filter()->all();
    }

    /** Живые сотрудники, кому можно дать задачу. @return list<int> */
    public static function staffIds(): array
    {
        return User::withRole(Role::Admin, Role::Moderator)->whereNull('rejected_at')->where('is_demo', false)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Исполнитель задачи — один (у дела менеджера — сам менеджер). @return list<int> */
    public function for(Draft $draft): array
    {
        $ids = $this->all($draft);

        return $draft->kind === Kind::Manager ? $ids : array_slice($ids, 0, 1);
    }

    /** @return list<int> */
    private function all(Draft $draft): array
    {
        if ($draft->users !== null) {
            return $draft->kind === Kind::Manager ? $draft->users : ($this->alive($draft->users) ?: $this->fallback());
        }
        if ($draft->offerId && isset($this->pins[$draft->offerId])) {
            return $this->pins[$draft->offerId];
        }
        // Закупки и Каркаде — один человек (14.12.2026, владелец: «всем, что связано с закупками и Каркаде, занимается Андрей, убирай
        // эти задачи у модеров»): любое дело по машине Каркаде — тому, кто в «Кто что делает» ведёт «Закупка: выбрать
        // цены» (`Kind::BatchPurchase`). Переданная руками задача (`pins`) — как передали.
        if ($draft->vendorId && $draft->vendorId === $this->carcade) {
            if ($purchases = $this->byKind(Kind::BatchPurchase)) {
                return $purchases;
            }
        }

        // «Принять по нашей цене» — у того же, кто выбирает подтверждения: своей строки в «Кто что делает» у неё нет.
        $kind = $draft->kind === Kind::AcceptAgreed ? Kind::BatchBids : $draft->kind;
        // Новую цену сделки (28.12.2026) решает только админ: строка «Кто что делает», нет её — кто согласует «Беру в работу».
        if ($kind === Kind::PriceTalk) {
            return $this->admins($this->byKind($kind)) ?: $this->admins($this->byKind(Kind::TakeApprove)) ?: $this->fallback();
        }

        return $this->byKind($kind, $draft->vendorId) ?: ($draft->stageId ? ($this->performers[$draft->stageId] ?? []) : []) ?: $this->fallback();
    }

    /** Из людей строки — только админы. @param list<int> $ids @return list<int> */
    private function admins(array $ids): array
    {
        return $ids ? User::withRole(Role::Admin)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->values()->all() : [];
    }

    /** По «Кто что делает»: строка поставщика, иначе вида. @return list<int> */
    public function byKind(Kind $kind, ?int $vendorId = null): array
    {
        $row = ($vendorId ? $this->rows->first(fn (TaskOwner $r) => $r->kind === $kind->value && (int) $r->vendor_id === $vendorId) : null)
            ?? $this->rows->first(fn (TaskOwner $r) => $r->kind === $kind->value && $r->vendor_id === null);

        return $this->alive($row?->user_ids ?? []);
    }

    /** «Всё нераспределённое» — строка `fallback`, никого — админы, кроме владельца. @return list<int> */
    public function fallback(): array
    {
        $row = $this->rows->first(fn (TaskOwner $r) => $r->kind === Kind::FALLBACK);
        $ids = $this->alive($row?->user_ids ?? []);

        return $ids ?: once(fn () => User::withRole(Role::Admin)->whereNull('rejected_at')->where('is_demo', false)->get()
            ->reject(fn (User $u) => $u->isOwner())->pluck('id')->map(fn ($id) => (int) $id)->values()->all());
    }

    /** Норма срока вида: правка в «Кто что делает», иначе умолчание; `none` — без срока. */
    public function norm(Kind $kind): ?string
    {
        $norm = $this->rows->first(fn (TaskOwner $r) => $r->kind === $kind->value && $r->vendor_id === null)?->norm;

        return $norm === 'none' ? null : ($norm ?? $kind->norm());
    }

    public function urgent(Kind $kind): bool
    {
        return $this->rows->first(fn (TaskOwner $r) => $r->kind === $kind->value && $r->vendor_id === null)?->urgent ?? $kind->urgent();
    }

    /** @param  array<int|string>  $ids @return list<int> */
    private function alive(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => isset($this->staff[$id]))));
    }
}

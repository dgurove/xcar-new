<?php

namespace App\Tasks\Actions;

use App\Tasks\Kind;
use App\Tasks\Owners;
use App\Tasks\Sync;
use App\Tasks\TaskOwner;

/**
 * «Кто что делает» (13.12.2026, только админ): вид задачи (и исключение по поставщику) → человек, норма срока, «Срочное». Открытые
 * задачи этого вида переходят к новому человеку при следующей сверке (переданные руками — нет).
 */
final class SetTaskOwners
{
    /** @param list<int> $userIds @param ?string $norm `Kind::NORMS`; null — не трогать */
    public function __invoke(string $kind, ?int $vendorId, array $userIds, ?string $norm = null, ?bool $urgent = null, bool $remove = false): void
    {
        if ($remove && $vendorId) {
            TaskOwner::where('kind', $kind)->where('vendor_id', $vendorId)->delete();
        } else {
            $row = TaskOwner::firstOrNew(['kind' => $kind, 'vendor_id' => $vendorId]);
            // Ответственный один (27.12.2026).
            $row->user_ids = array_slice(array_values(array_intersect(array_map('intval', $userIds), Owners::staffIds())), 0, 1);
            if (! $vendorId && $kind !== Kind::FALLBACK) {
                $default = Kind::tryFrom($kind)?->norm() ?? 'none';
                $row->norm = $norm === null || $norm === $default ? null : $norm;
                $row->urgent = $urgent === null || $urgent === (Kind::tryFrom($kind)?->urgent() ?? false) ? null : $urgent;
            }
            $row->save();
        }
        // Раскладка поменялась — открытые задачи вида к новым людям сразу, а не через минуту.
        // Замки — внутри самой сверки (`Sync::full`): две разом открыли бы одну задачу дважды.
        dispatch(fn () => rescue(fn () => Sync::full(false), report: true))->afterResponse();
    }
}

<?php

namespace App\Tasks\Actions;

use App\Tasks\Kind;
use App\Tasks\Owners;
use App\Tasks\Sync;
use App\Tasks\TaskOwner;

/**
 * «Кто что делает» (13.12.2026, только админ): вид задачи (и исключение по поставщику) → люди, норма срока, «Срочное». Открытые
 * задачи этого вида переходят к новым людям при следующей сверке (переданные руками — нет).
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
            $row->user_ids = array_values(array_intersect(array_map('intval', $userIds), Owners::staffIds()));
            if (! $vendorId && $kind !== Kind::FALLBACK) {
                $default = Kind::tryFrom($kind)?->norm() ?? 'none';
                $row->norm = $norm === null || $norm === $default ? null : $norm;
                $row->urgent = $urgent === null || $urgent === (Kind::tryFrom($kind)?->urgent() ?? false) ? null : $urgent;
            }
            $row->save();
        }
        // Раскладка поменялась — открытые задачи вида к новым людям сразу, а не через минуту.
        // Под замком раскладки, как и сама сверка в `TabIndex`: две сверки разом открыли бы одну задачу дважды.
        dispatch(fn () => rescue(fn () => \Illuminate\Support\Facades\Cache::lock('tab-index', 120)->block(20, fn () => Sync::full(false)), report: true))->afterResponse();
    }
}

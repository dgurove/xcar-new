<?php

namespace App\Vendors\Actions;

use App\Offers\Pricing;
use App\Vendors\B2bTerm;
use App\Vendors\Vendor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Вариант B2B вендора — завести или поправить (01.12.2026, «Настройки → B2B», `Admin\B2bController`): название, «Показывать
 * страховой», «По умолчанию». Надбавки по диапазонам и условия — у каждого варианта свои (`SaveB2bMatrix`, `SaveB2bConditions`),
 * здесь не правятся; новый вариант берёт диапазоны и надбавки первого как заготовку, условий у него нет. «По умолчанию» — отметка `is_default` (одна у вендора) и показ страховой: по
 * нему закупочная из писем, СМС и бота (`Pricing::rulesFor`); порядок вариантов (`move`, «‹ ›» в окне варианта, 04.12.2026) — только
 * для показа, умолчание от него не зависит. Последнее показанное не скрыть: страховой нечего было бы выбрать.
 * Снимки у предложений правка не трогает — у них то, что выбрали тогда.
 */
final class SaveB2bTerm
{
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'active' => ['boolean'], 'first' => ['boolean'],
        ];
    }

    public function __invoke(Vendor $vendor, array $data, ?B2bTerm $term = null): B2bTerm
    {
        return DB::transaction(function () use ($vendor, $data, $term) {
            $all = B2bTerm::where('vendor_id', $vendor->id)->ordered()->lockForUpdate()->get();
            // Новый вариант — заготовка: диапазоны и надбавки как у первого, дальше правятся только у него (`SaveB2bMatrix`).
            $term ??= new B2bTerm(['vendor_id' => $vendor->id, 'position' => ($all->max('position') ?? -1) + 1,
                'floor_rules' => $all->first()?->rules() ?? Pricing::rulesFor($vendor)]);
            // Умолчание снимают, отмечая другой вариант: сняли галку у нынешнего — сказать словами, а не молча оставить (`B2bTerm::pick`).
            if ($term->exists && ! ($data['first'] ?? false) && B2bTerm::pick($all)?->is($term)) {
                throw ValidationException::withMessages(['first' => 'По умолчанию всегда один вариант: нужно отметить другой']);
            }
            $active = (bool) ($data['active'] ?? false) || (bool) ($data['first'] ?? false);
            if (! $active && ! $all->where('active', true)->reject(fn (B2bTerm $t) => $t->is($term))->count()) {
                throw ValidationException::withMessages(['active' => 'Страховая должна видеть хотя бы одно условие']);
            }
            $term->fill([
                'name' => trim((string) $data['name']),
                'active' => $active,
            ])->save();
            if ($data['first'] ?? false) {
                // Умолчание одно: у остальных отметка снимается, порядок не трогается.
                B2bTerm::where('vendor_id', $vendor->id)->whereKeyNot($term->id)->where('is_default', true)->get()
                    ->each(fn (B2bTerm $t) => $t->update(['is_default' => false]));
                $term->update(['is_default' => true]);
            }

            return $term;
        });
    }

    /** «‹» / «›» в окне варианта: на место соседа слева (−1) или справа (+1); на краю — ничего. Порядок — 0..n заново. */
    public function move(B2bTerm $term, int $step): void
    {
        DB::transaction(function () use ($term, $step) {
            $all = B2bTerm::where('vendor_id', $term->vendor_id)->ordered()->lockForUpdate()->get()->values();
            $i = $all->search(fn (B2bTerm $t) => $t->is($term));
            $j = $i === false ? null : $i + ($step < 0 ? -1 : 1);
            if ($j === null || ! isset($all[$j])) {
                return;
            }
            $order = $all->all();
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
            foreach ($order as $n => $t) {
                if ($t->position !== $n) {
                    $t->update(['position' => $n]);
                }
            }
        });
    }

    /** Подключить вендора: первое условие «Стандарт» — с его нынешними ступенями. */
    public function connect(Vendor $vendor): B2bTerm
    {
        return B2bTerm::where('vendor_id', $vendor->id)->ordered()->first()
            ?? B2bTerm::create(['vendor_id' => $vendor->id, 'name' => 'Стандарт', 'position' => 0, 'active' => true, 'is_default' => true, 'floor_rules' => Pricing::rulesFor($vendor)]);
    }

    /** Удалить условие: у предложений остаётся снимок; последнее показанное — нельзя. */
    public function delete(B2bTerm $term): void
    {
        $left = B2bTerm::where('vendor_id', $term->vendor_id)->whereKeyNot($term->id)->where('active', true)->exists();
        if (! $left) {
            throw ValidationException::withMessages(['active' => 'Это последнее условие, которое видит страховая']);
        }
        $term->delete();
    }
}

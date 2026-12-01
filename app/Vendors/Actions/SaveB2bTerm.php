<?php

namespace App\Vendors\Actions;

use App\Offers\Pricing;
use App\Vendors\B2bTerm;
use App\Vendors\Vendor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Условие B2B вендора — завести или поправить (01.12.2026, «Настройки → B2B», `Admin\B2bController`). Ступени — как у шкалы
 * (`Pricing::clean`), дни — пустые или 1–365. «По умолчанию» ставит условие первым и показанным страховой: по нему же
 * закупочная из писем, СМС и бота (`Pricing::rulesFor`). Последнее показанное не скрыть: страховой нечего было бы выбрать.
 * Снимки у предложений правка не трогает — у них то, что выбрали тогда.
 */
final class SaveB2bTerm
{
    public static function rules(): array
    {
        $days = ['nullable', 'integer', 'between:1,365'];

        return [
            'name' => ['required', 'string', 'max:60'],
            'floor_rules' => ['required', 'string', 'max:2000', fn ($a, $v, $fail) => Pricing::clean($v) === null ? $fail('Диапазоны не сходятся: границы должны расти, последний — «дальше»') : null],
            'final_price' => ['boolean'], 'no_auction' => ['boolean'], 'active' => ['boolean'], 'first' => ['boolean'],
            'binding_days' => $days, 'pay_days' => $days, 'pickup_days' => $days,
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function __invoke(Vendor $vendor, array $data, ?B2bTerm $term = null): B2bTerm
    {
        return DB::transaction(function () use ($vendor, $data, $term) {
            $all = B2bTerm::where('vendor_id', $vendor->id)->ordered()->lockForUpdate()->get();
            $term ??= new B2bTerm(['vendor_id' => $vendor->id, 'position' => ($all->max('position') ?? -1) + 1]);
            $active = (bool) ($data['active'] ?? false) || (bool) ($data['first'] ?? false);
            if (! $active && ! $all->where('active', true)->reject(fn (B2bTerm $t) => $t->is($term))->count()) {
                throw ValidationException::withMessages(['active' => 'Хоть одно условие страховая должна видеть']);
            }
            $term->fill([
                'name' => trim((string) $data['name']),
                'floor_rules' => Pricing::clean($data['floor_rules']),
                'final_price' => (bool) ($data['final_price'] ?? false),
                'no_auction' => (bool) ($data['no_auction'] ?? false),
                'binding_days' => ($data['binding_days'] ?? null) ?: null,
                'pay_days' => ($data['pay_days'] ?? null) ?: null,
                'pickup_days' => ($data['pickup_days'] ?? null) ?: null,
                'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'active' => $active,
            ])->save();
            if ($data['first'] ?? false) {
                // Первым — остальные следом в прежнем порядке.
                $all->reject(fn (B2bTerm $t) => $t->is($term))->values()
                    ->each(fn (B2bTerm $t, int $i) => $t->update(['position' => $i + 1]));
                $term->update(['position' => 0]);
            }

            return $term;
        });
    }

    /** Подключить вендора: первое условие «Стандарт» — с его нынешними ступенями. */
    public function connect(Vendor $vendor): B2bTerm
    {
        return B2bTerm::where('vendor_id', $vendor->id)->ordered()->first()
            ?? B2bTerm::create(['vendor_id' => $vendor->id, 'name' => 'Стандарт', 'position' => 0, 'active' => true, 'floor_rules' => Pricing::rulesFor($vendor)]);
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

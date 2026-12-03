<?php

namespace App\Http\Admin;

use App\Offers\SupplierNudge;
use App\Offers\SupplierNudgeLog;
use App\Support\Settings;
use App\Vendors\Vendor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Настройки → Напоминания поставщикам» (01.12.2026, владелец: «в кабинете админа раздел, чтобы всё настраивалось удобно —
 * частота, статистика напоминаний»; `Offers\SupplierNudge`). Карточка на правило: строки настроек (нажатие — шторка правила),
 * числа (ждут ответа, напомним в 12:00, напомнили за 30 дней, ответили), последние напоминания строками; «Все напоминания» —
 * `?log=<правило>` страницами.
 */
class SupplierNudgeController
{
    public function index(Request $request)
    {
        $candidates = SupplierNudge::candidates()->groupBy('kind');
        $since = now()->subDays(30);
        $kinds = collect(array_diff(array_keys(SupplierNudge::DEFAULTS), SupplierNudge::MANUAL))->mapWithKeys(function (string $kind) use ($candidates, $since) {
            $rule = SupplierNudge::rule($kind);
            $waiting = $candidates->get($kind, collect());
            // Напомним в ближайшие 12:00 — пора по правилу и с потолком писем в день одному поставщику.
            $perVendor = [];
            $due = $waiting->filter(function ($c) use ($kind, $rule, &$perVendor) {
                if (SupplierNudge::wait($c['position'], $kind)) {
                    return false;
                }
                $v = (int) $c['offer']->vendor_id;
                $perVendor[$v] = ($perVendor[$v] ?? 0) + 1;

                return $rule['cap'] === 0 || $perVendor[$v] <= $rule['cap'];
            });
            $sent = SupplierNudgeLog::where('kind', $kind)->where('sent_at', '>=', $since);

            return [$kind => [
                'rule' => $rule,
                'waiting' => $waiting->count(),
                'due' => $due->count(),
                'sent' => (clone $sent)->count(),
                'answered' => (clone $sent)->whereNotNull('answered_at')->count(),
                'recent' => SupplierNudgeLog::where('kind', $kind)->with(['offer.car', 'vendor'])->latest('sent_at')->limit(5)->get(),
            ]];
        });
        $log = in_array($request->query('log'), array_keys(SupplierNudge::DEFAULTS), true)
            ? SupplierNudgeLog::where('kind', $request->query('log'))->with(['offer.car', 'vendor', 'by'])->latest('sent_at')->paginate(50)->withQueryString()
            : null;

        return view('admin.nudges.index', [
            'kinds' => $kinds,
            'log' => $log,
            'vendors' => Vendor::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, string $kind)
    {
        abort_unless(isset(SupplierNudge::DEFAULTS[$kind]) && ! in_array($kind, SupplierNudge::MANUAL, true), 404);
        $data = $request->validate([
            'first' => ['required', 'integer', 'min:1', 'max:365'],
            'repeat' => ['required', 'integer', 'min:1', 'max:365'],
            'max' => ['required', 'integer', 'min:0', 'max:100'],
            'cap' => ['required', 'integer', 'min:0', 'max:1000'],
            'vendors' => ['array'],
            'vendors.*' => ['integer', Rule::exists('vendors', 'id')],
        ], [], ['first' => 'Первое', 'repeat' => 'Повтор', 'max' => 'Не больше', 'cap' => 'В день одному поставщику']);
        // В шторке отмечены те, кому напоминаем; храним исключённых — новый вендор сразу «с напоминаниями».
        $on = array_map('intval', $data['vendors'] ?? []);
        $except = Vendor::whereNotIn('id', $on)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $all = (array) Settings::get(SupplierNudge::SETTING, []);
        $all[$kind] = ['on' => $request->boolean('on'), 'first' => (int) $data['first'], 'repeat' => (int) $data['repeat'],
            'max' => (int) $data['max'], 'cap' => (int) $data['cap'], 'except' => $except];
        Settings::put(SupplierNudge::SETTING, $all, $request->user()->id);

        return back()->with('toast', SupplierNudge::TITLES[$kind].': сохранено');
    }
}

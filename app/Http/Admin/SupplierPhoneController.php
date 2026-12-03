<?php

namespace App\Http\Admin;

use App\Offers\SupplierPhones;
use App\Support\Phone;
use App\Vendors\Vendor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Настройки → Номера поставщиков» (03.12.2026, `Offers\SupplierPhones`): реестр номеров сотрудников поставщиков, что менеджеру не
 * уходят никогда. Видит и снимает отметку админ; отметить номер («Это сотрудник поставщика» в шторке контакта) — и модератор.
 */
class SupplierPhoneController
{
    public function index(Request $request)
    {
        $q = Phone::normalize((string) $request->query('q'));
        $rows = DB::table('supplier_phones as s')->leftJoin('vendors as v', 'v.id', '=', 's.vendor_id')->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->when($q, fn ($w) => $w->where('s.phone', $q))
            ->orderByDesc('s.id')->select('s.*', 'v.name as vendor', 'u.name as user')->paginate(50)->withQueryString();

        return view('admin.supplier-phones.index', ['rows' => $rows, 'vendors' => Vendor::orderBy('name')->get(['id', 'name'])]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->canEditDeals(), 403);
        $data = $request->validate(['phone' => ['required', 'string', 'max:40'], 'vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')]]);
        $n = Phone::normalize($data['phone']) ?? throw ValidationException::withMessages(['phone' => 'Номер не похож на телефон']);
        if (SupplierPhones::has($n)) {
            return back()->with('toast', Phone::format($n).' уже в номерах поставщиков');
        }
        SupplierPhones::add($n, $data['vendor_id'] ?? null, SupplierPhones::MANUAL, by: $request->user())
            || throw ValidationException::withMessages(['phone' => 'Это номер сотрудника XCAR']);

        return back()->with('toast', Phone::format($n).': номер поставщика, из контактов владельца убран');
    }

    public function destroy(Request $request, string $phone)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $back = SupplierPhones::remove($phone, $request->user());

        return back()->with('toast', Phone::show($phone).' больше не номер поставщика'.($back ? ', вернули в контакты машин: '.$back : ''));
    }
}

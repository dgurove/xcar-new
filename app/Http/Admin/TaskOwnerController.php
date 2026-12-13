<?php

namespace App\Http\Admin;

use App\Tasks\Actions\SetTaskOwners;
use App\Tasks\Kind;
use App\Tasks\Owners;
use App\Tasks\TaskOwner;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Настройки → Кто что делает» (13.12.2026, вместо раскладки по вкладкам в «Ответственных»): виды задач группами — кто делает (аватары),
 * норма срока; нажатие — шторка с людьми галками, сроком и «Срочное»; у писем и ответов — исключения по поставщику. Только админ.
 */
final class TaskOwnerController
{
    public function index(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 404);
        $staff = User::whereIn('id', Owners::staffIds())->with(User::withAvatar())->orderBy('name')->get();

        return view('admin.task-owners.index', [
            'groups' => Kind::groups(),
            'rows' => TaskOwner::query()->orderBy('id')->get(),
            'staff' => $staff,
            'byId' => $staff->keyBy('id'),
            // Каркаде исключением не задаётся: все его дела у того, кто ведёт закупки (`Owners::for`, 14.12.2026).
            'vendors' => Vendor::orderBy('name')->when(\App\Http\Admin\OfferController::carcadeId(), fn ($q, $id) => $q->whereKeyNot($id))->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, string $kind, SetTaskOwners $set)
    {
        abort_unless($request->user()->isAdmin(), 404);
        abort_unless($kind === Kind::FALLBACK || Kind::tryFrom($kind), 404);
        $data = $request->validate([
            'users' => ['array'], 'users.*' => ['nullable', 'integer'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'norm' => ['nullable', Rule::in(Kind::NORMS)],
            'urgent' => ['nullable', 'boolean'],
            'remove' => ['nullable', 'boolean'],
        ]);
        $set($kind, isset($data['vendor_id']) ? (int) $data['vendor_id'] : null, array_filter((array) ($data['users'] ?? [])),
            $data['norm'] ?? null, $request->has('norm') ? $request->boolean('urgent') : null, $request->boolean('remove'));

        return back()->with('toast', $request->boolean('remove') ? 'Исключение снято' : 'Сохранено');
    }
}

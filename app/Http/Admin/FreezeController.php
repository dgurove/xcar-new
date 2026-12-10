<?php

namespace App\Http\Admin;

use App\Offers\Deal;
use App\Offers\Debts\Actions\FreezeAccess;
use App\Offers\Debts\Actions\LiftFreeze;
use App\Offers\Debts\DebtFreeze;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Заморозка доступа менеджера в CRM (01.12.2026, `Offers\Debts`): «Заморозить доступ» в шаге сделки и галками на странице менеджера
 * (обе шторки шлют сюда, `manager`), «Снять заморозку» — только поставивший. Маршруты — `ability:isAdmin`.
 */
class FreezeController
{
    /** Шторка «Заморозить доступ» страницы менеджера — по открытию (`x-admin.user-freeze`): долги считаются только тогда. */
    public function list(User $user)
    {
        abort_unless($user->hasDeals() && ! $user->isAdmin() && ! $user->isStaff(), 404);

        return view('admin.users.freeze-list', ['user' => $user]);
    }

    public function manager(Request $request, User $user, FreezeAccess $freeze)
    {
        $picks = collect((array) $request->input('picks', []))->filter(fn ($p) => is_string($p))->take(200)
            ->map(fn (string $p) => FreezeAccess::parsePick($p))->filter()->unique(fn (array $p) => $p[0].':'.$p[1])->values();
        $deals = Deal::whereIn('id', $picks->pluck(0))->where('buyer_id', $user->id)->get()->keyBy('id');
        $list = $picks->filter(fn (array $p) => $deals->has($p[0]))->map(fn (array $p) => [$deals[$p[0]], $p[1]])->values()->all();
        if (! $list) {
            return back()->with('toast-danger', 'Сделки не отмечены');
        }
        try {
            $made = $freeze->many($list, $request->user());
        } catch (ValidationException $e) {
            return back()->with('toast-danger', self::said($e));
        }

        return back()->with('toast', 'Доступ заморожен: '.$user->shortName().', '.count($made).' '.\App\Support\Plural::of(count($made), ['сделка', 'сделки', 'сделок']));
    }

    /** Ошибка действия — красным тостом: у шторок CRM нет поля под неё. */
    private static function said(ValidationException $e): string
    {
        return (string) collect($e->errors())->flatten()->first();
    }

    public function lift(Request $request, DebtFreeze $freeze, LiftFreeze $lift)
    {
        $lift($freeze, $request->user());

        return back()->with('toast', 'Заморозка снята');
    }
}

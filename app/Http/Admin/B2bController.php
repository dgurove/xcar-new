<?php

namespace App\Http\Admin;

use App\Users\Actions\AddPerson;
use App\Users\Actions\DecideAccess;
use App\Users\Actions\IssueInvite;
use App\Users\Actions\NewPassword;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Actions\SaveB2bConditions;
use App\Vendors\Actions\SaveB2bMatrix;
use App\Vendors\Actions\SaveB2bTerm;
use App\Vendors\B2bTerm;
use App\Vendors\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Настройки → B2B» (01.12.2026, владелец: «условия выставляем МЫ для страховых… по отдельности для каждого вендора; раздел
 * B2B в настройках CRM»; «у каждого сотрудника от страховой свои логин и пароль»). Только админ. Главная — подключённые вендоры
 * (есть условия или свои сотрудники) и «+ Подключить». Страница вендора — условия столбцами (вариант Б владельца: «сразу видно,
 * что за какую наценку»), нажатие по столбцу — шторка условия (`SaveB2bTerm`); ниже сотрудники страховой: «+ Сотрудник»
 * логином (`AddPerson`, пароль один раз шторкой входа), «Новый пароль» (`NewPassword` — почты у них нет), закрыть и открыть вход
 * (`DecideAccess`). Что они видят на b2b.xcar.ru — `Offers\Partner\PartnerOffers`.
 */
class B2bController
{
    public function index()
    {
        $people = User::query()->whereNotNull('vendor_id')->where(fn ($q) => self::staff($q));
        $vendors = Vendor::query()->whereNull('crm_vendor_id')
            ->where(fn ($q) => $q->whereExists(fn ($e) => $e->from('b2b_terms')->whereColumn('b2b_terms.vendor_id', 'vendors.id'))
                ->orWhereIn('id', (clone $people)->select('vendor_id')))
            ->orderBy('name')->get();

        return view('admin.b2b.index', [
            'vendors' => $vendors,
            'terms' => B2bTerm::whereIn('vendor_id', $vendors->pluck('id'))->selectRaw('vendor_id, count(*) as n')->groupBy('vendor_id')->pluck('n', 'vendor_id'),
            'people' => (clone $people)->whereIn('vendor_id', $vendors->pluck('id'))->selectRaw('vendor_id, count(*) as n, max(seen_at) as seen')->groupBy('vendor_id')->get()->keyBy('vendor_id'),
            'others' => Vendor::query()->whereNull('crm_vendor_id')->where('is_active', true)->whereNotIn('id', $vendors->pluck('id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** «+ Подключить»: первое условие «Стандарт» с его нынешними ступенями — и на страницу вендора. */
    public function connect(Request $request, SaveB2bTerm $save)
    {
        $data = $request->validate(['vendor_id' => ['required', Rule::exists('vendors', 'id')->whereNull('crm_vendor_id')]]);
        $vendor = Vendor::findOrFail($data['vendor_id']);
        $save->connect($vendor);

        return redirect('/settings/b2b/'.$vendor->id)->with('toast', $vendor->name.' подключена');
    }

    public function show(Vendor $vendor)
    {
        abort_if($vendor->crm_vendor_id, 404);

        return view('admin.b2b.show', [
            'vendor' => $vendor,
            'terms' => B2bTerm::of($vendor),
            'people' => User::where('vendor_id', $vendor->id)->where(fn ($q) => self::staff($q))
                ->orderByRaw('rejected_at is not null')->orderBy('first_name')->get(),
        ]);
    }

    public function storeTerm(Request $request, Vendor $vendor, SaveB2bTerm $save)
    {
        abort_if($vendor->crm_vendor_id, 404);
        $term = $save($vendor, $request->validate(SaveB2bTerm::rules(), [], self::NAMES));

        return $this->back($vendor, $term, 'Вариант «'.$term->name.'» добавлен');
    }

    public function updateTerm(Request $request, Vendor $vendor, B2bTerm $term, SaveB2bTerm $save)
    {
        abort_unless($term->vendor_id === $vendor->id, 404);
        $save($vendor, $request->validate(SaveB2bTerm::rules(), [], self::NAMES), $term);

        return $this->back($vendor, $term, 'Вариант «'.$term->name.'» сохранён');
    }

    /** «‹» / «›» в окне варианта — порядок для показа (умолчание не меняется). */
    public function moveTerm(Request $request, Vendor $vendor, B2bTerm $term, SaveB2bTerm $save)
    {
        abort_unless($term->vendor_id === $vendor->id, 404);
        $save->move($term, $request->validate(['dir' => ['required', 'in:left,right']])['dir'] === 'left' ? -1 : 1);

        // Окно варианта остаётся открытым — жать «‹ ›» дальше (общий сторож закрывает шторку после отправки, если сервер не просит иначе).
        return $this->back($vendor, $term, 'Порядок сохранён')->with('b2b-open', 'b2b-term-'.$term->id);
    }

    public function destroyTerm(Vendor $vendor, B2bTerm $term, SaveB2bTerm $save)
    {
        abort_unless($term->vendor_id === $vendor->id, 404);
        $save->delete($term);

        return redirect('/settings/b2b/'.$vendor->id)->with('toast', 'Вариант «'.$term->name.'» удалён');
    }

    /** Надбавка варианта в диапазоне (`SaveB2bMatrix::cell`). */
    public function cell(Request $request, Vendor $vendor, B2bTerm $term, SaveB2bMatrix $matrix)
    {
        $this->own($vendor, $term);
        // Поля приходят с разрядами и запятой: «100 000», «8,5».
        $request->merge(['rub' => \App\Support\Money::rubles($request->input('rub')), 'pct' => filled($request->input('pct')) ? str_replace([',', ' '], ['.', ''], (string) $request->input('pct')) : null]);
        // Границы — числом в данных, а не в запросе: ошибка вернёт в поле набранное с разрядами.
        $bounds = [];
        foreach (['from', 'to'] as $k) {
            if ($request->has($k)) {
                $bounds[$k] = filled($request->input($k)) ? \App\Support\Money::rubles($request->input($k)) : null;
            }
        }
        $matrix->cell($term, [...$request->validate(SaveB2bMatrix::cellRules(), [], ['rub' => 'рубли', 'pct' => 'проценты']), ...$bounds]);

        return $this->back($vendor, $term, 'Диапазон сохранён');
    }

    /** «+ Диапазон» варианта — делит его последний. */
    public function addRange(Vendor $vendor, B2bTerm $term, SaveB2bMatrix $matrix)
    {
        $this->own($vendor, $term);
        $matrix->add($term);

        return $this->back($vendor, $term, 'Диапазон добавлен');
    }

    public function destroyRange(Vendor $vendor, B2bTerm $term, int $range, SaveB2bMatrix $matrix)
    {
        $this->own($vendor, $term);
        $matrix->remove($term, $range);

        return $this->back($vendor, $term, 'Диапазон убран');
    }

    /** «+ Условие» варианта: встроенное с днями или своё с названием и значением. */
    public function storeCondition(Request $request, Vendor $vendor, B2bTerm $term, SaveB2bConditions $conditions)
    {
        $this->own($vendor, $term);
        $data = $request->validate(['key' => ['required', 'string', 'in:own,'.implode(',', array_keys(SaveB2bConditions::BUILTIN))],
            'name' => ['nullable', 'string', 'max:80'], 'value' => ['nullable', 'string', 'max:60']], [], ['name' => 'название', 'value' => 'значение']);
        $conditions->add($term, $data['key'], $data['value'] ?? null, $data['name'] ?? null);

        return $this->back($vendor, $term, 'Условие добавлено');
    }

    /** Строка условия: дни встроенного, название и значение своего. */
    public function updateCondition(Request $request, Vendor $vendor, B2bTerm $term, string $key, SaveB2bConditions $conditions)
    {
        $this->own($vendor, $term);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:80'], 'value' => ['nullable', 'string', 'max:60']], [], ['name' => 'название', 'value' => 'значение']);
        $conditions->set($term, self::key($key), $data['value'] ?? null, $data['name'] ?? null);

        return $this->back($vendor, $term, 'Условие сохранено');
    }

    /** «×» у условия: только у этого варианта. */
    public function destroyCondition(Vendor $vendor, B2bTerm $term, string $key, SaveB2bConditions $conditions)
    {
        $this->own($vendor, $term);
        $conditions->remove($term, self::key($key));

        return $this->back($vendor, $term, 'Условие убрано');
    }

    /** «+ Сотрудник»: человек логином (пустой — от вендора), пароль — шторкой входа один раз. */
    public function storePerson(Request $request, Vendor $vendor, IssueInvite $issue, AddPerson $add)
    {
        abort_if($vendor->crm_vendor_id, 404);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:60'],
            'last_name' => ['nullable', 'string', 'max:60'],
            'person_login' => ['nullable', 'string', 'max:32'],
        ], [], ['first_name' => 'имя', 'person_login' => 'логин']);
        $data += ['role' => Role::Supplier->value, 'vendor_id' => $vendor->id, 'expires_at' => now()->addDay()->format('Y-m-d H:i')];
        [, $credentials] = $add(fn () => $issue($request->user(), $data), $data);

        return back()->with('credentials', $credentials);
    }

    public function password(Vendor $vendor, User $user, NewPassword $new)
    {
        $this->guard($vendor, $user);

        return back()->with('credentials', $new($user));
    }

    /** Закрыть вход (выходит со всех устройств) или открыть снова. */
    public function access(Request $request, Vendor $vendor, User $user, DecideAccess $decide)
    {
        $this->guard($vendor, $user);
        if ($request->boolean('close')) {
            $decide->reject($user, $request->user());

            return back()->with('toast', $user->shortName().': вход закрыт');
        }
        $decide->approve($user, Role::Supplier, $request->user());

        return back()->with('toast', $user->shortName().': вход открыт');
    }

    /** Сотрудник страховой: поставщик или закрытый поставщик (вендор у закрытого остаётся). */
    private static function staff(Builder $q): Builder
    {
        return $q->whereJsonContains('roles', Role::Supplier->value)->orWhereNotNull('rejected_at');
    }

    /** Вариант этого вендора, иначе 404. */
    private function own(Vendor $vendor, B2bTerm $term): void
    {
        abort_unless($term->vendor_id === $vendor->id && ! $vendor->crm_vendor_id, 404);
    }

    /** Ключ строки условия: встроенный или «x{номер}» своего. */
    private static function key(string $key): string
    {
        abort_unless(isset(SaveB2bConditions::BUILTIN[$key]) || preg_match('/^x\d{1,3}$/', $key), 404);

        return $key;
    }

    /** На страницу вендора с тем же вариантом (`?v=`). */
    private function back(Vendor $vendor, B2bTerm $term, string $toast)
    {
        return redirect('/settings/b2b/'.$vendor->id.'?v='.$term->id)->with('toast', $toast);
    }

    private function guard(Vendor $vendor, User $user): void
    {
        abort_unless($user->vendor_id === $vendor->id && ($user->isSupplier() || $user->isRejected()), 404);
    }

    private const NAMES = ['name' => 'название', 'floor_rules' => 'наценка', 'binding_days' => 'срок обязывающего', 'pay_days' => 'оплата', 'pickup_days' => 'вывоз'];
}

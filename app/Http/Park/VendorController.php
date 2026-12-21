<?php

namespace App\Http\Park;

use App\Billing\Accrual;
use App\Billing\ActForm;
use App\Billing\Cadence;
use App\Billing\Invoice;
use App\Billing\Ledger;
use App\Billing\Party;
use App\Billing\PartyRules;
use App\Billing\Seller;
use App\Cars\Category;
use App\Http\Admin\OfferPhotoController;
use App\Mail\Scope;
use App\Mail\Template;
use App\Park\City;
use App\Park\ReportDoc;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Park\Yard;
use App\Support\Facets\Facet;
use App\Support\Facets\Facets;
use App\Support\ListPrefs;
use App\Support\Sort;
use App\Support\Surface;
use App\Vendors\Actions\SetLogo;
use App\Vendors\DocRequirement;
use App\Vendors\Kind;
use App\Vendors\Tariff;
use App\Vendors\TariffService;
use App\Vendors\Vendor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Вендоры на парковке (решение владельца 24.09.2026): список, карточка с пилюлями Обзор, Контакты, Тарифы, Деньги
 * и «Изменить» шторкой — реквизиты, договор, хранение, адреса и разбор заявок на приёмку, письма парковки, что
 * присылаем после приёма. Всё продажное — условия сделки, маршруты, ящик offer@/deal@, «Реализация», адреса писем
 * с предложениями, НДС цен предложений — в CRM (`Admin\VendorController`); парковка его не видит и не правит.
 */
class VendorController
{
    public const PRESETS = ['active' => 'Работаем', 'stored' => 'С ТС на парковке', 'inactive' => 'Не работаем'];

    public const PILLS = ['overview' => 'Обзор', 'contacts' => 'Контакты', 'tariffs' => 'Тарифы', 'money' => 'Оплаты'];

    /** Справочник — по имени (владелец 06.10.2026); дата и ТС на парковке — выбором. */
    public const SORTS = ['name' => ['Имя', 'asc'], 'created' => ['Дата добавления', 'desc'], 'stored' => ['ТС на парковке', 'desc']];

    public function index(Request $request)
    {
        // Фрейм карточки — только ради окна «Фильтр» (21.12.2026: чипы и сортировка — окном, как в CRM); своей карточки у строки нет.
        $detail = \App\Support\Detail::of($request, fn () => null);
        if ($detail->framed()) {
            return $detail->response();
        }
        $facets = Facets::for($request, 'park-vendors', Facet::column('kind', 'Тип', ['тип', 'типа', 'типов'], 'vendors.kind')->enum(Kind::class, 'plural'));
        ListPrefs::sync($request, 'park-vendors', keep: [...$facets->keys(), 'sort'], view: false);
        $sort = Sort::from($request->query('sort'), self::SORTS, 'name');
        // Сортировка — первой строкой окна «Фильтр» (`Facets::sorted`, 21.12.2026): до `apply`, окно рисуется там.
        $facets->sorted($sort);
        $preset = array_key_exists($request->query('preset', ''), self::PRESETS) ? $request->query('preset') : 'active';
        $q = trim((string) $request->query('q'));
        $vendors = $facets->apply(Vendor::onPark())->with(['contacts', 'party'])->withCount(['vehicles as stored_count' => fn ($q) => $q->where('state', VehicleState::Stored)])
            ->search($q)
            ->orderBy(match ($sort->key) {
                'created' => 'created_at', 'stored' => 'stored_count', default => 'name'
            }, $sort->dir())->orderBy('id')->get();
        $counts = ['active' => $vendors->where('is_active', true)->count(), 'stored' => $vendors->where('stored_count', '>', 0)->count(), 'inactive' => $vendors->where('is_active', false)->count()];

        return view('park.vendors.index', [
            'detail' => $detail,
            // Лупа — по всем вендорам, мимо пилюли и чипа.
            'vendors' => $q !== '' ? $vendors : match ($preset) {
                'stored' => $vendors->where('stored_count', '>', 0), 'inactive' => $vendors->where('is_active', false), default => $vendors->where('is_active', true)
            },
            // Пилюля есть, пока в ней кто-то есть (как в «Заявках» и «Оплатах»): «Не работаем» без вендоров не рисуется.
            'preset' => $preset, 'presets' => array_filter(self::PRESETS, fn ($label, $key) => $key === $preset || $counts[$key] > 0, ARRAY_FILTER_USE_BOTH),
            'counts' => $counts, 'q' => $q, 'facets' => $facets, 'sort' => $sort,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'kind' => ['required', Rule::enum(Kind::class)]]);
        // Вендор уже есть в CRM (пишет нам о продаже) — парковка начинает работать с ним же, второй не заводится.
        $vendor = Vendor::findOrCreateByName($data['name'], ['kind' => $data['kind'], 'on_park' => true]);
        if (! $vendor->wasRecentlyCreated) {
            if ($vendor->on_park) {
                return back()->withInput()->withErrors(['name' => 'Такой вендор уже есть']);
            }
            $vendor->update(['on_park' => true]);
        }

        return redirect("/vendors/{$vendor->id}")->with('toast', 'Добавлен');
    }

    public function show(Request $request, Vendor $vendor)
    {
        abort_unless($vendor->on_park, 404);
        abort_if(($city = City::of($request->user())) && ! Vendor::ofParkCity($city)->whereKey($vendor->id)->exists(), 404);
        // Тарифы вендора — настройки, управляющему их нет; ставки за сутки он видит в обзоре. Приёмщику (`User::parkMoney`,
        // 30.10.2026) обзор и оплаты — деньги (условия хранения, ставки, долг): ему только контакты.
        $pills = match (true) {
            $request->user()->isParkAdmin() => self::PILLS,
            $request->user()->parkMoney() => array_diff_key(self::PILLS, ['tariffs' => 1]),
            default => array_intersect_key(self::PILLS, ['contacts' => 1]),
        };
        $pill = array_key_exists($request->query('pill', ''), $pills) ? $request->query('pill') : array_key_first($pills);
        $vendor->load(['contacts.yard', 'media']);
        $data = [
            'vendor' => $vendor,
            'pill' => $pill,
            'pills' => $pills,
            'base' => "/vendors/{$vendor->id}",
            'crm' => Surface::Crm->url("/settings/vendors/{$vendor->id}"),
            'templates' => Template::where('scope', Scope::Park)->orderBy('name')->pluck('name', 'id'),
            'docs' => DocRequirement::cases(),
            'yards' => Yard::where('is_active', true)->orderBy('name')->pluck('name', 'id'),
        ];

        if ($pill === 'tariffs') {
            // Прайсу площадки нужны моделями (id и имя), а в $data они уже списком для форм — берём его версию.
            $data = self::tariffData($request, $vendor) + $data;
        } elseif ($pill === 'money') {
            // Контрагент на чтение не создаётся: без счетов долг — только не выставленное хранение по ТС вендора.
            $party = Party::forVendor($vendor, false);
            $stored = Vehicle::where('vendor_id', $vendor->id)->where('state', VehicleState::Stored)->with(['yard'])->orderBy('accepted_at')->get();
            $data += [
                'party' => $party->id ? $party : null,
                'debt' => $party->id ? Ledger::debtOf($party) : ['owed_to_us' => 0, 'we_owe' => 0, 'overdue' => 0],
                'unbilled' => $stored->mapWithKeys(fn (Vehicle $v) => [$v->id => round(collect(Accrual::storage($v))->where('payer', 'vendor')->sum('amount') + (float) $v->charges()->whereNull('invoice_id')->whereNull('voided_at')->when($party->id, fn ($q) => $q->where('party_id', $party->id))->sum('amount'), 2)]),
                'stored' => $stored,
                'invoices' => $party->id ? Invoice::ofPark()->where('party_id', $party->id)->with(['vehicle'])->latest('issued_at')->latest('id')->get() : collect(),
            ];
        } elseif ($pill === 'overview') {
            $data += [
                'vehicles' => Vehicle::where('vendor_id', $vendor->id)->where('state', VehicleState::Stored)->with(['yard'])->orderBy('accepted_at')->get(),
                'contract' => $vendor->getFirstMedia('contract'),
            ];
        }

        return view('park.vendors.show', $data);
    }

    /** Прайс: базовые строки и, если есть вендор, его строки поверх; площадка — из адреса. */
    public static function tariffData(Request $request, ?Vendor $vendor): array
    {
        $yards = Yard::orderBy('name')->get();
        $yardId = $request->query('yard') ? (int) $request->query('yard') : null;
        $rows = Tariff::query()->activeOn()->where(fn ($q) => $q->whereNull('vendor_id')->when($vendor, fn ($q) => $q->orWhere('vendor_id', $vendor->id)))
            ->where(fn ($q) => $q->whereNull('yard_id')->when($yardId, fn ($q) => $q->orWhere('yard_id', $yardId)))
            ->orderBy('from_day')->orderBy('valid_from')->get();

        return [
            'yards' => $yards,
            'yardId' => $yardId,
            'rows' => $rows,
            'categories' => Category::cases(),
            'services' => TariffService::cases(),
            'tariffVendor' => $vendor,
        ];
    }

    public function update(Request $request, Vendor $vendor, SetLogo $setLogo)
    {
        $data = $request->validate(Vendor::rules($vendor) + [
            'party' => ['nullable', 'array'],
            'party.name' => ['nullable', 'string', 'max:200'],
            'agreement_number' => ['nullable', 'string', 'max:60'],
            'agreement_date' => ['nullable', 'date'],
            'agreement_until' => ['nullable', 'date'],
            'tow_agreement_number' => ['nullable', 'string', 'max:60'],
            'tow_agreement_date' => ['nullable', 'date'],
            'act_form' => ['nullable', Rule::enum(ActForm::class)],
            'payment_days' => ['nullable', 'integer', 'between:0,365'],
            'storage_payer' => ['required', Rule::in(['vendor', 'owner', 'nobody'])],
            'buyer_pays_late' => ['boolean'],
            'billing_edo' => ['boolean'],
            'release_without_payment' => ['boolean'],
            'qr' => ['boolean'],
            'auto_sale' => ['boolean'],
            'buyer_rate_multiplier' => ['required', 'numeric', 'between:0,20'],
            'billing_cadence' => ['required', Rule::enum(Cadence::class)],
            'park_seller' => ['nullable', Rule::enum(Seller::class)],
            'home_yard_id' => ['nullable', Rule::exists('park_yards', 'id')],
            'report_template_id' => ['nullable', Rule::exists('mail_templates', 'id')->where('scope', Scope::Park->value)],
            'refusal_template_id' => ['nullable', Rule::exists('mail_templates', 'id')->where('scope', Scope::Park->value)],
            'park_senders' => ['nullable', 'string', 'max:2000'],
            'intake_docs' => ['nullable', 'array'],
            'intake_docs.*' => [Rule::enum(DocRequirement::class)],
            'intake_note' => ['nullable', 'string', 'max:2000'],
            'intake_report_docs' => ['nullable', 'array'],
            'intake_report_docs.*' => [Rule::enum(ReportDoc::class)->except([ReportDoc::Other])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ] + self::partyRules() + SetLogo::RULES);
        $senders = Vendor::parseSenders($data['park_senders'] ?? null);
        if ($taken = Vendor::takenSender($senders, Scope::Park, $vendor)) {
            return back()->withInput()->withErrors(['park_senders' => $taken]);
        }
        $requisites = $data['party'] ?? [];
        unset($data['party'], $data['qr']);
        $vendor->update(array_merge($data, [
            'park_senders' => $senders,
            'intake_docs' => array_values($data['intake_docs'] ?? []),
            'intake_report_docs' => array_values($data['intake_report_docs'] ?? []),
            'is_active' => $request->boolean('is_active'),
            'buyer_pays_late' => $request->boolean('buyer_pays_late'),
            'billing_edo' => $request->boolean('billing_edo'),
            'release_without_payment' => $request->boolean('release_without_payment'),
            // Анкеты и QR — с момента включения: на прежние заявки и продажи не отвечаем; выключили — пусто.
            'qr_since' => $request->boolean('qr') ? ($vendor->qr_since ?? now()) : null,
            'auto_sale' => $request->boolean('auto_sale'),
            // ИП — по умолчанию: пустое значение, чтобы новый продавец парковки не приходилось вписывать всем.
            'park_seller' => ($data['park_seller'] ?? null) === Seller::Park->value ? null : ($data['park_seller'] ?? null),
        ]));

        $this->saveRequisites($vendor, $requisites);
        $setLogo($vendor, $request);

        return back()->with('toast', 'Сохранено');
    }

    /** Реквизиты в форме вендора — поля его контрагента (`party[...]`), правила общие с «Реквизитами». */
    private static function partyRules(): array
    {
        $rules = PartyRules::rules();

        return collect(self::REQUISITES)->mapWithKeys(fn ($f) => ['party.'.$f => $rules[$f]])->all();
    }

    private const REQUISITES = ['inn', 'kpp', 'legal_address', 'bank_name', 'account', 'corr_account', 'bik', 'payment_purpose'];

    /**
     * Реквизиты вендора живут только в контрагенте (29.10.2026). Его ещё нет и поля пусты — не заводится; юрлицо
     * стёрли — контрагент зовётся именем вендора (имя у него обязательное).
     */
    private function saveRequisites(Vendor $vendor, array $fields): void
    {
        $fields = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $fields);
        if (! $vendor->party && ! array_filter($fields)) {
            return;
        }
        $party = Party::forVendor($vendor);
        $party->update((array_key_exists('name', $fields) ? ['name' => $fields['name'] ?? $vendor->name] : []) + array_intersect_key($fields, array_flip(self::REQUISITES)));
    }

    public function contract(Request $request, Vendor $vendor)
    {
        $request->validate(['file' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx']]);
        $vendor->clearMediaCollection('contract');
        $vendor->addMediaFromRequest('file')->usingFileName(OfferPhotoController::safeName($request->file('file')->getClientOriginalName()))->toMediaCollection('contract');

        return back()->with('toast', 'Договор приложен');
    }

    public function dropContract(Vendor $vendor)
    {
        $vendor->clearMediaCollection('contract');

        return back()->with('toast', 'Договор убран');
    }

    public function destroy(Vendor $vendor)
    {
        if ($vendor->offers()->exists() || $vendor->vehicles()->exists()) {
            return back()->withErrors(['vendor' => 'У вендора есть предложения или ТС на парковке']);
        }
        $vendor->delete();

        return redirect('/vendors')->with('toast', 'Удалён');
    }
}

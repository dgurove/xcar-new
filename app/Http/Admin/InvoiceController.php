<?php

namespace App\Http\Admin;

use App\Billing\Actions\IssueDealInvoice;
use App\Billing\ChargeKind;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Offers\Offer;
use App\Workflow\Track;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Счёт по сделке из CRM («Ещё счёт»): плательщик — менеджер, его покупатель или новый, база — по виду, строку собирает
 * `IssueDealInvoice`. Только подбор и прочее: счёт за ТС один и ставится сам (`SyncDealInvoices`), его сумма, НДС и плательщик
 * меняются в сделке (16.12.2026, владелец по 835137/2026: ручной второй счёт за ТС встал с НДС 5 % ПРАЙМ при договоре
 * комиссии без НДС — «колхоз»).
 */
class InvoiceController
{
    public function create(Request $request)
    {
        $offer = Offer::where('number', $request->query('offer'))->with(['deal.buyer.party', 'vendor'])->firstOrFail();
        $deal = $offer->deal;
        abort_unless($deal && $deal->buyer, 404);
        $party = Party::forUser($deal->buyer);
        $position = $offer->position(Track::Sale);

        return view('admin.invoices.create', [
            'offer' => $offer, 'deal' => $deal, 'party' => $party,
            'parties' => Party::where('is_self', false)->orderBy('name')->pluck('name', 'id')->put('new', 'Новый плательщик'),
            'existing' => $deal->invoices()->with('party')->get(),
            'due' => $position?->deadline_at?->toDateString() ?? now()->addDays(14)->toDateString(),
            'kinds' => [ChargeKind::Selection->value => ChargeKind::Selection->label(), ChargeKind::Other->value => ChargeKind::Other->label()],
            // Сумма по виду (18.11.2026: наш счёт — за вычетом вознаграждения менеджера): подбор — то, что менеджер платит за подбор
            // (`Deal::selectionDue`; у ПРАЙМ — услуги подбора `Deal::ours`).
            'bases' => [
                'selection' => $deal->rewardPending() && ! $deal->namesBuyer() ? null : max(0, (int) ($deal->paysSelection() || $deal->isGarageManager() ? $deal->selectionDue() : $deal->ours())),
                // Прочее — без подстановки: цена минус вознаграждение здесь была бы тем же счётом за ТС под другим словом.
                'other' => null,
            ],
            'partyKinds' => PartyKind::options(),
            'kind' => $deal->paysSelection() || $deal->isGarageManager() ? ChargeKind::Selection->value : ChargeKind::Other->value,
        ]);
    }

    public function store(Request $request, IssueDealInvoice $issue)
    {
        $offer = Offer::where('number', $request->query('offer'))->with('deal')->firstOrFail();
        $deal = $offer->deal;
        abort_unless($deal, 404);
        $data = $request->validate([
            'party_id' => ['required', Rule::when(fn () => $request->input('party_id') !== 'new', ['exists:billing_parties,id'])],
            'party_name' => ['required_if:party_id,new', 'nullable', 'string', 'max:200'], 'party_kind' => ['nullable', Rule::enum(PartyKind::class)],
            'party_inn' => ['nullable', 'digits_between:10,12'], 'party_phone' => ['nullable', 'string', 'max:20'],
            'kind' => ['required', 'in:selection,other'], 'title' => ['required_if:kind,other', 'nullable', 'string', 'max:160'],
            'amount' => ['required', 'numeric', 'min:1'], 'due_at' => ['required', 'date'], 'notes' => ['nullable', 'string', 'max:1000'],
        ], ['title.required_if' => 'Нужна строка счёта: за что']);
        $party = $data['party_id'] === 'new'
            ? Party::create(['kind' => PartyKind::tryFrom($data['party_kind'] ?? '') ?? PartyKind::Person, 'name' => $data['party_name'], 'inn' => $data['party_inn'] ?? null, 'phone' => $data['party_phone'] ?? null])
            : Party::findOrFail($data['party_id']);
        $invoice = $issue($deal, $request->user(), $party, ChargeKind::from($data['kind']), (float) $data['amount'], Carbon::parse($data['due_at']),
            $data['notes'] ?? null, filled($data['title'] ?? null) ? $data['title'] : null);

        // Счёт выставляют из сделки — туда и возвращаемся.
        return redirect($deal ? "/work/deals/{$deal->id}" : "/offers/{$offer->number}")->with('toast', 'Счёт '.$invoice->label().' выставлен');
    }
}

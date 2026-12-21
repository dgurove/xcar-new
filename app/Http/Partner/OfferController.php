<?php

namespace App\Http\Partner;

use App\Cars\Car;
use App\Cars\IdentityTaken;
use App\Offers\Actions\DeleteDraft;
use App\Offers\Actions\UpdateOffer;
use App\Offers\Offer;
use App\Offers\Partner\FindClaim;
use App\Offers\Partner\Handover;
use App\Offers\Partner\PartnerOffers;
use App\Offers\Partner\SendPrices;
use App\Offers\Pricing;
use App\Support\Facets\Common;
use App\Support\Facets\Facets;
use App\Support\ListPrefs;
use App\Support\Portion;
use App\Support\Sort;
use App\Support\Table\Column;
use App\Support\Table\ColRole;
use App\Support\Table\Table;
use App\Vendors\B2bTerm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Partner XCAR (07.11.2026): список черновиков вендора поставщика без закупочной, окно «Номер убытка» и редактор.
 * Видимость — одна дверь `PartnerOffers`; чужое — 404. Никакой автоматики на экранах: ни источников полей, ни разбора
 * текста, ни Мигторга — поставщик вписывает сам.
 */
class OfferController
{
    public const SORTS = ['created' => ['Дата заведения', 'desc'], 'city' => ['Город', 'asc'], 'title' => ['Марка, модель', 'asc']];

    public function index(Request $request)
    {
        // Фрейм карточки — только ради окна «Фильтр» (21.12.2026: чипы и сортировка — окном, как в CRM); своей карточки у строки нет.
        $detail = \App\Support\Detail::of($request, fn () => null);
        if ($detail->framed()) {
            return $detail->response();
        }
        $user = $request->user();
        $facets = Facets::for($request, 'partner-offers', Common::city('offers.settlement_id'), Common::category(Car::sql('offers', 'category')));
        ListPrefs::sync($request, 'partner-offers', keep: $facets->keys());
        $sort = Sort::from($request->query('sort'), self::SORTS, '-created');
        // Сортировка — первой строкой окна «Фильтр» (`Facets::sorted`, 21.12.2026): до `apply`, окно рисуется там.
        $facets->sorted($sort);
        $searching = filled($request->query('q'));

        $q = PartnerOffers::for($user)->notEmptyDraft()->with(['settlement', 'car.brand', 'car.model']);
        if ($searching) {
            $q->searchCrm(trim((string) $request->query('q')));
        }
        $facets->apply($q);
        $total = (clone $q)->count();
        $dir = $sort->dir();
        match ($sort->key) {
            'city' => $q->orderByRaw("(select name from settlements where settlements.id = offers.settlement_id) {$dir} nulls last"),
            'title' => $q->orderByRaw('(select brands.name from cars join brands on brands.id = cars.brand_id where cars.id = offers.car_id) '.$dir.' nulls last'),
            default => $q->orderBy('offers.created_at', $dir),
        };
        $q->orderByDesc('offers.id');

        $offers = Portion::of($request, $q, $total);

        return view('partner.offers.index', [
            'detail' => $detail,
            // Всегда таблица порциями (`?vid=` здесь нет: вид у партнёра один).
            'offers' => $offers,
            'covers' => MediaController::covers($offers->getCollection()),
            'waiting' => PartnerOffers::priced(PartnerOffers::for($user))->count(),
            'terms' => B2bTerm::of($user->vendor_id, shown: true),
            'sort' => $sort,
            'facets' => $facets,
            'searching' => $searching,
        ]);
    }

    /** Таблица списка — одно описание на шапку и строки `partner/offers/row`; `terms` — у вендора больше одного условия B2B. */
    public static function table(bool $terms = false): Table
    {
        return Table::of(...array_filter([
            // Главный кадр — машину узнают глазом (08.11.2026); ширина ровно под кадр, его не меряют.
            new Column('photo', '', role: ColRole::Kind, rem: 4, fixed: true),
            new Column('title', 'Марка, модель', grow: true, sort: 'title'),
            new Column('ref', '№ убытка', from: 'sm', role: ColRole::Code, rem: 10),
            new Column('city', 'Город', from: 'sm', clip: true, sort: 'city', role: ColRole::Place, rem: 8),
            // Цена прямо в строке (08.11.2026): оценочная полем, закупочная рядом на лету; Enter сохраняет (`price_row`).
            new Column('value', 'Максимальная ставка', from: 'sm', role: ColRole::Amount, rem: 9.5, fixed: true),
            // Условие B2B рядом с ценой (01.12.2026): системный выбор, когда их больше одного.
            $terms ? new Column('term', 'Условия', from: 'sm', role: ColRole::Amount, rem: 9, fixed: true) : null,
            new Column('floor', 'Наше предложение', from: 'sm', role: ColRole::Amount, rem: 10.5, fixed: true),
            // Вписанная цена ждёт «Отправить» (08.11.2026): кнопка у строки, все сразу — над списком.
            new Column('send', '', from: 'sm', role: ColRole::Amount, rem: 7, fixed: true),
            new Column('created', 'Заведено', from: 'sm', sort: 'created', cell: 'nums whitespace-nowrap', role: ColRole::When, rem: 7.5),
        ]));
    }

    /** Окно «Номер убытка»: открыть своё, вернуть своё из архива, завести новое или «уже в работе». */
    public function find(Request $request, FindClaim $find)
    {
        $data = $request->validate(['claim_ref' => ['required', 'string', 'max:60']], [], ['claim_ref' => 'номер убытка']);
        [$result, $offer] = $find($request->user(), $data['claim_ref']);
        if ($result === FindClaim::BUSY) {
            throw ValidationException::withMessages(['claim_ref' => 'ТС с этим номером уже в работе']);
        }
        MediaController::forget($request->user()->id);

        return redirect("/offers/{$offer->id}");
    }

    public function edit(Request $request, Offer $offer)
    {
        $user = $request->user();
        abort_unless(PartnerOffers::opens($user, $offer), 404);
        $offer->load(['settlement', 'media', 'vendor']);

        // Условия B2B вендора — строками в «Цене» (01.12.2026); ступени итога — выбранного (вписанного раньше) или первого.
        $terms = B2bTerm::of($offer->vendor_id, shown: true);

        return view('partner.offers.edit', [
            'offer' => $offer,
            'terms' => $terms,
            'rules' => OfferRequest::term($offer, $offer->partner_price_at ? $offer->b2b_term_id : null)?->rules() ?? Pricing::rulesFor($offer),
            'queue' => $this->queue($user, $offer),
        ]);
    }

    /**
     * Сохранить черновик (08.11.2026, владелец: «автоматически не отправлять»): вписанная оценочная ставит закупочную — у нас
     * предложение сразу «Без продажной», а у него остаётся с «Отправить» (`partner_price_at`). «Отправить» в редакторе
     * (`then=send`) — сохранить и сразу отправить, дальше следующее. Цена из строки списка (`price_row`) — ответ JSON.
     */
    public function update(OfferRequest $request, Offer $offer, UpdateOffer $update, SendPrices $send)
    {
        $user = $request->user();
        abort_unless(PartnerOffers::opens($user, $offer), 404);
        $held = $offer->heldByPartner();
        $payload = $request->payload($offer);
        try {
            DB::transaction(function () use ($update, $offer, $payload, $user) {
                $update($offer, $payload, $user);
                if (isset($payload['floor_price'])) {
                    $offer->refresh()->forceFill(['partner_price_at' => now()])->save();
                }
            });
        } catch (IdentityTaken $e) {
            // Номер или VIN у другой машины — без её номера и названия (`IdentityTaken` их называет).
            throw ValidationException::withMessages([$e->field === 'vin' ? 'vin' : 'claim_ref' => 'ТС с этим '.($e->field === 'vin' ? 'VIN' : 'номером').' уже в работе']);
        }
        Handover::after($offer, $held);
        MediaController::forget($user->id);
        $offer->refresh();

        if ($request->wantsJson()) {
            return response()->json(['priced' => $offer->partner_price_at !== null, 'floor' => $offer->floor_price, 'waiting' => PartnerOffers::priced(PartnerOffers::for($user))->count()]);
        }
        if ($request->input('then') === 'send' && $send($user, $offer)) {
            $next = $this->next($user, $offer);

            return redirect($next ? "/offers/{$next->id}" : '/offers')->with('toast', 'Цена отправлена: '.$offer->titleWithYear());
        }

        return redirect(PartnerOffers::opens($user, $offer) ? "/offers/{$offer->id}" : '/offers')->with('toast', 'Сохранено');
    }

    /** «Отправить» у строки (JSON) и «Отправить N» над списком — вписанные цены уходят к нам (`SendPrices`). */
    public function send(Request $request, SendPrices $send, ?Offer $offer = null)
    {
        $user = $request->user();
        abort_if($offer && ! PartnerOffers::opens($user, $offer), 404);
        $n = $send($user, $offer);
        if ($request->wantsJson()) {
            return response()->json(['sent' => $n, 'waiting' => PartnerOffers::priced(PartnerOffers::for($user))->count()]);
        }

        return redirect('/offers')->with('toast', $n ? 'Отправлено: '.$n : 'Нечего отправлять');
    }

    /** Свой черновик без цены — удалить можно (опечатка в номере, завёл не то). Чужой — только наш человек. */
    public function destroy(Request $request, Offer $offer, DeleteDraft $delete)
    {
        $user = $request->user();
        abort_unless(PartnerOffers::opens($user, $offer) && $offer->isDeletableBy($user), 404);
        $delete($offer, $user);
        MediaController::forget($user->id);

        return redirect('/offers')->with('toast', 'Черновик удалён');
    }

    /**
     * Место в очереди для «3 из 57 ‹ ›» в редакторе (08.11.2026): тот же порядок, что список по умолчанию и `next` — новые
     * сверху. Черновика в очереди нет (пустой, только что заведённый) — null.
     *
     * @return array{at: int, total: int, prev: ?int, next: ?int}|null
     */
    private function queue($user, Offer $offer): ?array
    {
        $all = fn () => PartnerOffers::for($user)->notEmptyDraft();
        $before = fn ($q) => $q->where(fn ($w) => $w->where('offers.created_at', '>', $offer->created_at)
            ->orWhere(fn ($e) => $e->where('offers.created_at', $offer->created_at)->where('offers.id', '>', $offer->id)));
        if (! $all()->whereKey($offer->id)->exists()) {
            return null;
        }
        $prev = $before($all())->orderBy('offers.created_at')->orderBy('offers.id')->value('offers.id');
        $next = $all()->whereKeyNot($offer->id)->where(fn ($q) => $q->where('offers.created_at', '<', $offer->created_at)
            ->orWhere(fn ($e) => $e->where('offers.created_at', $offer->created_at)->where('offers.id', '<', $offer->id)))
            ->orderByDesc('offers.created_at')->orderByDesc('offers.id')->value('offers.id');

        return ['at' => $before($all())->count() + 1, 'total' => $all()->count(), 'prev' => $prev, 'next' => $next];
    }

    /** Следующий в его списке после этого (по дате заведения, как список по умолчанию); этот был последним — первый списка. */
    private function next($user, Offer $offer): ?Offer
    {
        $rest = fn () => PartnerOffers::for($user)->notEmptyDraft()->whereKeyNot($offer->id)->orderByDesc('offers.created_at')->orderByDesc('offers.id');

        return $rest()->where(fn ($q) => $q->where('offers.created_at', '<', $offer->created_at)->orWhere(fn ($e) => $e->where('offers.created_at', $offer->created_at)->where('offers.id', '<', $offer->id)))->first()
            ?? $rest()->first();
    }
}

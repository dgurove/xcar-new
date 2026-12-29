<?php

namespace App\Http\Admin;

use App\Billing\PartyRules;
use App\Offers\Actions\EditContract;
use App\Offers\Actions\SaveDealContract;
use App\Offers\ContractEdit;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DkpDocument;
use App\Offers\Dkp\Contract;
use App\Support\Money;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * ДКП сделки в CRM (05.10.2026): сотрудник по сканам страховой вносит продавца — собственника по СТС — и документы ТС;
 * договор — страницей на печать и PDF. Покупателя вносит менеджер (`Cabinet\DealContractController`) или админ за него.
 */
class DealContractController
{
    /** Плательщик сделки — один на счёт и ссылку (`SetDealPayer`, строка «Плательщик» в «Продаже», 16.11.2026). */
    public function payer(Request $request, Deal $deal, \App\Offers\Actions\SetDealPayer $set)
    {
        abort_unless($request->user()->canEditDeals() && $deal->buyer_id && $deal->moneyOpen(), 404);
        $party = $set($deal, $request->user(), $request->validate(\App\Offers\Actions\SetDealPayer::rules(), \App\Offers\Actions\SetDealPayer::messages()));

        return back()->with('toast', 'Платит '.$party->name);
    }

    /**
     * Собственник по договору комиссии — шторка «Собственник» (`x-deal.owner`, 25.11.2026): сам поставщик, распознанный из
     * договора комиссии, поправить нынешнего или другой — физлицо, ИП или организация (`SetDealOwner`).
     */
    public function owner(Request $request, Deal $deal, \App\Offers\Actions\SetDealOwner $set)
    {
        abort_unless($request->user()->canEditDeals() && \App\Offers\Actions\SetDealOwner::allows($deal), 404);
        $mode = $request->validate(['mode' => ['required', Rule::in(\App\Offers\Actions\SetDealOwner::MODES)]])['mode'];
        $rules = ['commission_no' => ['nullable', 'string', 'max:40']];
        if (in_array($mode, ['edit', 'new'], true)) {
            PartyRules::squeeze($request, 'owner');
            $rules += PartyRules::passport('owner', owner: true);
        }
        $data = $request->validate($rules, PartyRules::messages('owner'), ['owner.name' => 'ФИО'] + PartyRules::buyerLabels('owner'));
        $party = $set($deal, $request->user(), $mode, $data);

        return back()->with('toast', 'Собственник: '.\App\Offers\Actions\SetDealOwner::label($party));
    }

    /** «Отправить менеджеру» у счёта сделки (16.11.2026): до того у менеджера «Счёт готовится». */
    public function showInvoice(Request $request, Deal $deal, \App\Billing\Invoice $invoice, \App\Offers\Actions\ShowToManager $show)
    {
        // Менеджера нет (гараж «Себе») — счёт покупателю отдают сами, здесь отмечают (22.12.2026, «Счёт передали покупателю» в шаге).
        abort_unless($invoice->deal_id === $deal->id && ($deal->buyer_id || ($deal->staffLed() && ! $deal->viaSupplier())), 404);
        // Реквизиты покупателя в счёте — только проверенными (26.11.2026, `CheckBuyer`).
        if (\App\Offers\Actions\CheckBuyer::onInvoice($deal, $invoice)) {
            \App\Offers\Actions\CheckBuyer::gate($deal);
        }
        $show->invoice($deal, $invoice, $request->user());

        return back()->with('toast', $deal->buyer_id ? \App\Billing\PayOffer::sent($invoice->fresh()) : \App\Billing\PayOffer::invoiceName($invoice->fresh()).' передан покупателю');
    }

    /**
     * «Отправить менеджеру» одной кнопкой счёт за ТС и ссылку на подбор (25.11.2026, владелец: «блоки со ссылкой на подбор и счётом
     * объединить и у них обоих сделать кнопку «Отправить», которая и то и то отправляет»): каждый, что менеджер ещё не видит, — тем же
     * `ShowToManager::invoice`, что «Отправить менеджеру» у счёта и «Выставить» у ссылки (ссылка — в чат).
     */
    public function sendBills(Request $request, Deal $deal, \App\Offers\Actions\ShowToManager $show)
    {
        abort_unless($deal->buyer_id && $request->user()->canEditDeals(), 404);
        $bills = $deal->issuedInvoices()->whereIn('kind', [\App\Billing\ChargeKind::Sale, \App\Billing\ChargeKind::Selection])
            ->where('state', \App\Billing\InvoiceState::Issued)->whereNull('shown_at')->get();
        abort_if($bills->isEmpty(), 404);
        if ($bills->contains(fn ($i) => \App\Offers\Actions\CheckBuyer::onInvoice($deal, $i))) {
            \App\Offers\Actions\CheckBuyer::gate($deal);
        }
        \Illuminate\Support\Facades\DB::transaction(fn () => $bills->each(fn ($i) => $show->invoice($deal, $i, $request->user())));

        return back()->with('toast', $bills->count() > 1 ? 'Счёт и ссылка на подбор у менеджера' : \App\Billing\PayOffer::sent($bills->first()->fresh()));
    }

    /** Счёт за ТС и ссылка на подбор сделки (не аннулированные), ключами `sale` и `selection`. @return array<string, \App\Billing\Invoice> */
    private function pairBills(Deal $deal): array
    {
        $bills = $deal->issuedInvoices()->whereIn('kind', [\App\Billing\ChargeKind::Sale, \App\Billing\ChargeKind::Selection])
            ->where('state', '!=', \App\Billing\InvoiceState::Void)->latest('id')->get();

        return array_filter(['sale' => $bills->firstWhere('kind', \App\Billing\ChargeKind::Sale), 'selection' => $bills->firstWhere('kind', \App\Billing\ChargeKind::Selection)]);
    }

    /** Поля шторки оплаты (`x-deal.payment-sheet`): за что, как, сколько, когда. @return array{0: \App\Billing\Invoice, 1: float, 2: \App\Billing\PaymentSource, 3: \Illuminate\Support\Carbon} */
    private function paymentFields(Request $request, Deal $deal): array
    {
        $request->merge(['amount' => blank($request->input('amount')) ? null : \App\Support\Money::rubles($request->input('amount'))]);
        $data = $request->validate(['for' => ['required', 'in:sale,selection'], 'source' => ['required', 'in:bank,cash'], 'amount' => ['required', 'integer', 'min:1'],
            'paid_at' => ['nullable', 'date']], ['amount.required' => 'Сколько получили', 'for.required' => 'За что оплата']);
        $invoice = $this->pairBills($deal)[$data['for']] ?? throw \Illuminate\Validation\ValidationException::withMessages(['for' => 'Такого счёта у сделки нет']);

        return [$invoice, (float) $data['amount'], \App\Billing\PaymentSource::from($data['source']),
            isset($data['paid_at']) ? \Illuminate\Support\Carbon::parse($data['paid_at'], 'Europe/Moscow') : now()];
    }

    /** Оплату вписали руками в этой сделке (наличные или банк без операции выписки и ЮKassa) — её можно поправить и удалить. */
    public static function manualPayment(\App\Billing\Payment $p): bool
    {
        return ! $p->voided_at && in_array($p->source, [\App\Billing\PaymentSource::Cash, \App\Billing\PaymentSource::Bank], true)
            && ! \App\Billing\Bank\Transaction::where('payment_id', $p->id)->exists()
            && ! \App\Billing\Acquiring\AcquiringPayment::where('payment_id', $p->id)->exists();
    }

    /**
     * «Оплата получена…» группы «Счёт и подбор» (25.11.2026, владелец: «выбор, за что оплата получена, в какой форме и сколько — счёт
     * оплатили частью наличными или подбор частью или полностью», «и чтобы редактировать можно было»): одна оплата за раз.
     */
    public function billsPaid(Request $request, Deal $deal, \App\Billing\Actions\RecordPayment $record)
    {
        abort_unless($request->user()->canEditDeals(), 404);
        [$invoice, $amount, $source, $at] = $this->paymentFields($request, $deal);
        // Подбор отмечает только принимающий оплату подбора (08.12.2026, `FeeTakers`).
        \App\Billing\FeeTakers::guard($request->user(), $invoice, 'for');
        $record($invoice, $request->user(), $amount, $at, $source);

        return back()->with('toast', 'Записано: '.\App\Support\Money::rub($amount).' '.($invoice->kind === \App\Billing\ChargeKind::Selection ? 'за подбор' : 'за счёт за ТС'));
    }

    /** Правка вписанной руками оплаты: прежняя гаснет, новая встаёт с новыми полями (одной транзакцией). */
    public function updatePayment(Request $request, Deal $deal, \App\Billing\Payment $payment, \App\Billing\Actions\RecordPayment $record, \App\Billing\Actions\VoidPayment $void)
    {
        abort_unless($request->user()->canEditDeals() && $payment->invoice?->deal_id === $deal->id && self::manualPayment($payment), 404);
        \App\Billing\FeeTakers::guard($request->user(), $payment->invoice, 'for');
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $deal, $payment, $record, $void) {
            $void($payment, $request->user(), 'Исправлено');
            [$invoice, $amount, $source, $at] = $this->paymentFields($request, $deal->fresh());
            \App\Billing\FeeTakers::guard($request->user(), $invoice, 'for');
            $record($invoice, $request->user(), $amount, $at, $source);
            $deal->offer->log(\App\Offers\OfferEventType::Note, $request->user(), ['text' => 'Оплата исправлена: '.\App\Support\Money::rub((float) $payment->amount).' → '
                .\App\Support\Money::rub($amount).($source === \App\Billing\PaymentSource::Cash ? ' наличными' : ' безналом').' '.($invoice->kind === \App\Billing\ChargeKind::Selection ? 'за подбор' : 'за счёт за ТС')]);
        });

        return back()->with('toast', 'Оплата исправлена');
    }

    public function deletePayment(Request $request, Deal $deal, \App\Billing\Payment $payment, \App\Billing\Actions\VoidPayment $void)
    {
        abort_unless($request->user()->canEditDeals() && $payment->invoice?->deal_id === $deal->id && self::manualPayment($payment), 404);
        \App\Billing\FeeTakers::guard($request->user(), $payment->invoice);
        $void($payment, $request->user(), 'Удалена в сделке');
        $deal->offer->log(\App\Offers\OfferEventType::Note, $request->user(), ['text' => 'Оплата удалена: '.\App\Support\Money::rub((float) $payment->amount)]);

        return back()->with('toast', 'Оплата удалена');
    }

    /** «Напомнить» группы «Счёт и подбор»: про счёт и ссылку — одним сообщением (`NudgeInvoice::nowMany`), позже — обоим по плану. */
    public function nudgeBills(Request $request, Deal $deal, \App\Billing\Actions\NudgeInvoice $nudge)
    {
        abort_unless($request->user()->canEditDeals() && $deal->buyer_id, 404);
        $data = $request->validate(['when' => ['required', 'in:now,days,cancel'], 'days' => ['nullable', 'integer', 'min:1', 'max:30']]);
        $bills = collect($this->pairBills($deal))->values();
        if ($data['when'] === 'cancel') {
            $bills->each(fn ($i) => $nudge->cancel($i, $request->user()));

            return back()->with('toast', 'Не напоминаем');
        }
        $due = $bills->filter(fn ($i) => \App\Billing\Actions\NudgeInvoice::allows($i));
        if ($due->isEmpty()) {
            return back()->with('toast', 'Напоминать не о чем: оплачено или менеджер уже приложил документ об оплате');
        }
        if ($data['when'] === 'days') {
            $due->each(fn ($i) => $nudge->later($i, (int) ($data['days'] ?? 1), $request->user()));

            return back()->with('toast', 'Напомним '.$due->first()->fresh()->nudge_at->timezone('Europe/Moscow')->format('d.m').' в 10:00');
        }
        $nudge->nowMany($due, $request->user());

        return back()->with('toast', 'Напомнили менеджеру');
    }

    /** «Отозвать» счёт за ТС и ссылку на подбор вместе (25.11.2026, пункт «⋯» группы «Счёт и подбор»): что ещё можно отозвать. */
    public function recallBills(Request $request, Deal $deal, \App\Offers\Actions\ShowToManager $show)
    {
        abort_unless($request->user()->canEditDeals(), 404);
        $bills = $deal->issuedInvoices()->whereIn('kind', [\App\Billing\ChargeKind::Sale, \App\Billing\ChargeKind::Selection])->get()
            ->filter(fn ($i) => \App\Offers\Actions\ShowToManager::canRecallInvoice($i));
        abort_if($bills->isEmpty(), 404);
        \Illuminate\Support\Facades\DB::transaction(fn () => $bills->each(fn ($i) => $show->recallInvoice($deal, $i, $request->user())));

        return back()->with('toast', 'Счёт и ссылка на подбор отозваны у менеджера');
    }

    /** «Отозвать» отправленный счёт (19.11.2026, `ShowToManager::recallInvoice`). */
    public function recallInvoice(Request $request, Deal $deal, \App\Billing\Invoice $invoice, \App\Offers\Actions\ShowToManager $show)
    {
        abort_unless($invoice->deal_id === $deal->id, 404);
        $show->recallInvoice($deal, $invoice, $request->user());

        return back()->with('toast', 'Счёт отозван у менеджера');
    }

    /**
     * «Напомнить менеджеру» про отправленный счёт (19.11.2026, `NudgeInvoice`): `when=now` — сейчас, `days` — через столько дней в 10:00,
     * `cancel` — «Не напоминать» (снять план).
     */
    public function nudgeInvoice(Request $request, Deal $deal, \App\Billing\Invoice $invoice, \App\Billing\Actions\NudgeInvoice $nudge)
    {
        abort_unless($invoice->deal_id === $deal->id && $deal->buyer_id, 404);
        $data = $request->validate(['when' => ['required', 'in:now,days,cancel'], 'days' => ['nullable', 'integer', 'min:1', 'max:30']]);
        if ($data['when'] === 'cancel') {
            $nudge->cancel($invoice, $request->user());

            return back()->with('toast', 'Не напоминаем');
        }
        if (! \App\Billing\Actions\NudgeInvoice::allows($invoice)) {
            return back()->with('toast', 'Напоминать не о чем: счёт оплачен или менеджер уже приложил документ об оплате');
        }
        if ($data['when'] === 'days') {
            $nudge->later($invoice, (int) ($data['days'] ?? 1), $request->user());

            return back()->with('toast', 'Напомним '.$invoice->fresh()->nudge_at->timezone('Europe/Moscow')->format('d.m').' в 10:00');
        }
        $nudge->now($invoice, $request->user());

        return back()->with('toast', 'Напомнили менеджеру');
    }

    /** «Отозвать» отправленный договор (19.11.2026, `ShowToManager::recallContract`). */
    public function recallContract(Request $request, Deal $deal, \App\Offers\Actions\ShowToManager $show)
    {
        abort_unless($deal->hasContract(), 404);
        $edited = \App\Offers\ContractEdit::has($deal);
        $show->recallContract($deal, $request->user());

        return back()->with('toast', 'Договор отозван у менеджера'.($edited ? ', заполненный файл удалён' : ''));
    }

    /**
     * «Выставить» комиссию (18.11.2026): то же «Отправить менеджеру» (`ShowToManager` — в чат ссылкой), ответ — JSON с текстом для
     * буфера обмена: `issue_controller` кладёт его туда на том же нажатии (ClipboardItem с обещанием).
     */
    public function issueInvoice(Request $request, Deal $deal, \App\Billing\Invoice $invoice, \App\Offers\Actions\ShowToManager $show)
    {
        abort_unless($invoice->deal_id === $deal->id && $deal->buyer_id, 404);
        // Ссылку — только когда поставщик согласовал: отказ словами — в `ShowToManager` (`Deal::awaitsSupplier`, 11.12.2026).
        // Страница устарела: деньги сделки поправили, счёт перевыставился (11.12.2026, сделка 459: подбор 150 000 → 130 000, счёт
        // 845 аннулирован, вместо него 846, а открытая страница четыре раза слала 845 — «Этот счёт уже не действует», владелец:
        // «ссылка не отправляется»). Отправляется счёт, что встал на его место: того же вида, заведённый позже и живой, — если он
        // такой один (у сделки бывает и «ещё счёт» подбора); иначе прежний отказ словами, и страница перечитывается.
        if ($invoice->state === \App\Billing\InvoiceState::Void) {
            $next = \App\Billing\Invoice::where('deal_id', $deal->id)->where('direction', 'issued')->where('kind', $invoice->kind)
                ->where('state', '!=', \App\Billing\InvoiceState::Void)->where('id', '>', $invoice->id)->get();
            $invoice = $next->count() === 1 ? $next->first() : $invoice;
        }
        $invoice = $show->invoice($deal, $invoice, $request->user());
        $link = $invoice->openLink();

        return response()->json([
            'copy' => $link ? $link->message()."\n".$link->url() : \App\Billing\PayOffer::line($invoice),
            'toast' => $link ? 'Выставлено, ссылка в чате и в буфере' : 'Выставлено, менеджер видит в сделке',
        ]);
    }

    /** «Отправить менеджеру» у договора (16.11.2026): до того у менеджера «Договор готовится». */
    public function showContract(Request $request, Deal $deal, \App\Offers\Actions\ShowToManager $show)
    {
        abort_unless($deal->hasContract() && $deal->buyer_id, 404);
        \App\Offers\Actions\CheckBuyer::gate($deal);
        $show->contract($deal, $request->user());

        return back()->with('toast', 'Договор отправлен менеджеру');
    }

    /**
     * «Напомнить менеджеру» приложить подписанный договор (26.11.2026, владелец: Алина «видит, подгрузили договор или нет, и если что
     * сама подгрузит или напомнит менеджеру»): сообщением в чат сделки от площадки — оно же уведомление менеджеру.
     */
    public function nudgeSigned(Request $request, Deal $deal)
    {
        abort_unless($request->user()->canEditDeals() && $deal->buyer_id && $deal->isActive(), 404);
        \App\Offers\Actions\NudgeSignedContract::run($deal, $request->user());

        return back()->with('toast', 'Напомнили менеджеру');
    }

    /** Оригиналы (26.11.2026, `Offers\Originals`): где документ и трек СДЭК. */
    public function original(Request $request, Deal $deal, \App\Offers\Original $original)
    {
        abort_unless($request->user()->canEditDeals() && $original->deal_id === $deal->id, 404);
        $data = $request->validate(['state' => ['required', 'string'], 'track' => ['nullable', 'string', 'max:60'],
            'kind' => ['nullable', 'in:'.implode(',', array_keys(\App\Offers\Originals::SIGNED))]]);
        // Совком, редкий вариант: доверенность вместо договора комиссии с актом — тем же «Сохранить», вместе с остальным.
        $kind = isset(\App\Offers\Originals::SIGNED[$original->kind]) ? ($data['kind'] ?? null) : null;
        \App\Offers\Originals::update($original, $data['state'], $data['track'] ?? null, $request->user(), $kind);

        return back()->with('toast', $original->title.': '.$original->fresh()->place());
    }

    /** «+ Документ» в оригиналах: доп. соглашение и прочее. */
    public function originalAdd(Request $request, Deal $deal)
    {
        abort_unless($request->user()->canEditDeals() && $deal->isActive(), 404);
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'to' => ['required', 'in:'.implode(',', array_keys(\App\Offers\Originals::DESTINATIONS))]],
            ['title.required' => 'Что за документ']);
        \App\Offers\Originals::add($deal, $data['title'], $data['to'], $request->user());

        return back()->with('toast', 'Добавлено: '.$data['title']);
    }

    public function originalRemove(Request $request, Deal $deal, \App\Offers\Original $original)
    {
        abort_unless($request->user()->canEditDeals() && $original->deal_id === $deal->id, 404);
        \App\Offers\Originals::remove($original, $request->user());

        return back()->with('toast', 'Убрано: '.$original->title);
    }

    /** «Завести документы» оригиналов — сделка на шаге, а документов нет. */
    public function originalOpen(Request $request, Deal $deal)
    {
        abort_unless($request->user()->canEditDeals() && $deal->isActive(), 404);
        \App\Offers\Originals::ensure($deal);

        return back()->with('toast', 'Документы заведены');
    }

    /** Попросить менеджера прислать оригиналы, что у него (сообщением в чат сделки). */
    public function originalNudge(Request $request, Deal $deal)
    {
        abort_unless($request->user()->canEditDeals(), 404);

        return back()->with('toast', \App\Offers\Originals::nudge($deal, $request->user()) ? 'Написали менеджеру' : 'У менеджера ничего не ждём');
    }

    /** Скан оригинала «Приложить» (`x-ui.photo-pdf`): фото и файлы — одним документом. */
    public function originalScan(Request $request, Deal $deal, \App\Offers\Original $original, \App\Media\PhotosPdf $photos)
    {
        abort_unless($request->user()->canEditDeals() && $original->deal_id === $deal->id && $deal->isActive(), 404);
        $doc = $photos->fromRequest($request, $deal->offer->title());
        \App\Offers\Originals::attachScan($original, $doc['file'], $request->user());
        session()->flash('toast', $original->title.': скан приложен');

        return response()->json(['reload' => true, 'name' => $doc['name'], 'pages' => $doc['pages']]);
    }

    public function originalScanRemove(Request $request, Deal $deal, \App\Offers\Original $original, int $media)
    {
        abort_unless($request->user()->canEditDeals() && $original->deal_id === $deal->id, 404);
        \App\Offers\Originals::removeScan($original, $media, $request->user());

        return back()->with('toast', 'Скан убран');
    }

    /** Договор от страховой руками («страховой напрямую», 16.11.2026): файл к машине, открыт менеджеру (`SupplierContract`). */
    public function supplierContract(Request $request, Deal $deal)
    {
        abort_unless($request->user()->canEditDeals() && \App\Offers\SupplierContract::applies($deal), 404);
        $file = $request->validate(['file' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,heic,doc,docx']], ['file.required' => 'Файл не выбран'])['file'];
        \App\Offers\SupplierContract::attach($deal->offer, $file);
        $deal->offer->log(\App\Offers\OfferEventType::Note, $request->user(), ['text' => 'Договор от страховой приложен']);

        return back()->with('toast', 'Договор от страховой приложен');
    }

    /** «Закупочную как в договоре» в «Оплате поставщику» (04.12.2026, `TakeContractCost`): только админ CRM. */
    public function contractCost(Request $request, Deal $deal, \App\Offers\Actions\TakeContractCost $take)
    {
        abort_unless($request->user()->canManageCrm(), 403);
        $take($deal, $request->user());

        return back()->with('toast', 'Закупочная исправлена');
    }

    /**
     * Новый покупатель плиткой вида за менеджера (26.11.2026, владелец: «когда прикрепили покупателя, его ни от лица менеджера,
     * ни в CRM невозможно убрать»): черновик у договора (`OpenBuyerDraft`), шторка «Новый покупатель» (`cabinet.deals.buyer-draft`
     * с адресом CRM), «Сохранить» ставит покупателя менеджера сделки.
     */
    public function buyerNew(Request $request, Deal $deal, \App\Offers\Actions\OpenBuyerDraft $open)
    {
        abort_unless($request->user()->canEditDeals() && $deal->holderEditable() && ($deal->buyer || $deal->staffLed()) && ! $deal->isDirect(), 404);
        $kind = $request->validate(['kind' => ['required', 'in:person,ip,company']])['kind'];
        $open($deal, $kind);

        return back()->with('open_sheet', 'deal-buyer-new-'.$deal->id);
    }

    public function update(Request $request, Deal $deal, SaveDealContract $save)
    {
        // Покупатель для счёта поставщика без договора (03.11.2026, `Deal::collectsBuyer`) — только его часть, без ДКП.
        abort_unless($deal->collectsBuyer() || $deal->contract?->buyer_user_id, 404);
        // Покупатель за менеджера (20.10.2026, владелец: «пока менеджер не укажет покупателя, мы не можем закрыть сделку,
        // должна быть возможность указывать за него»): тот же выбор, что у менеджера, — его покупатели, сам менеджер
        // (`me` — покупатель сделки), данные для договора и кто платит по счёту ПРАЙМ.
        if (($request->hasAny(['buyer_id', 'payer', 'buyer'])) && ! $request->has('vehicle')) {
            abort_unless($deal->holderEditable(), 404);
            $rules = ['buyer_id' => ['nullable', 'string'], 'payer' => ['nullable', 'in:buyer,manager']];
            if ($request->has('buyer')) {
                $rules += PartyRules::passport('buyer', files: DealContract::cardFiled($deal, $request->input('buyer_id')));
                // Телефон покупателя — только здесь, в CRM (02.12.2026): сайт его не принимает (правила кабинета без него).
                $rules['buyer.phone'] = ['nullable', 'string', 'max:200'];
            }
            PartyRules::squeeze($request);
            $data = $request->validate($rules, PartyRules::messages(), ['buyer.name' => 'ФИО покупателя', 'buyer.phone' => 'телефон'] + PartyRules::buyerLabels());
            // «Всё верно» шторки проверки — только по дочитанному скану (04.12.2026, `Party::reading`).
            filled($request->input('then')) && \App\Offers\Actions\CheckBuyer::ready($deal);
            $contract = $save(DealContract::for($deal), $data, $request->user());
            // Данные покупателя вписал или поправил сотрудник — проверены (26.11.2026, `CheckBuyer`); из шторки проверки — и сразу
            // отправить то, ради чего проверяли (`then`).
            if ($request->has('buyer')) {
                \App\Offers\Actions\CheckBuyer::mark($deal->fresh(), $request->user());
                if ($then = $this->afterCheck($request, $deal->fresh())) {
                    return $then;
                }
            }
            // Выбрали покупателя без данных для договора — сразу их шторка со сканом паспорта, как у менеджера.
            $needs = ! empty($data['buyer_id']) && ($b = $contract->fresh()->buyer) && ! $b->party?->readyAsBuyer();

            return back()->with('open_sheet', $needs ? 'deal-buyer-data-'.$deal->id : null)
                ->with('toast', match (true) {
                    $deal->isPrime() && $deal->fresh()->hasManagerInvoice(sent: false) => 'Покупатель указан, счёт сформирован',
                    $request->has('buyer') => 'Данные покупателя сохранены',
                    default => 'Покупатель указан',
                });
        }
        abort_unless($deal->hasContract(), 404);
        // НДС договора — сегментом в карточке ДКП, сразу (14.11.2026, владелец: «бывает и без НДС, и 5 %, и 22 %»).
        if ($request->has('vat_rate') && ! $request->has('vehicle')) {
            // НДС договора — и модератору (18.11.2026, владелец: «полный доступ ко всему, что касается договоров и счетов»).
            abort_unless($request->user()->canEditDeals(), 403);
            $data = $request->validate(['vat_rate' => ['required', 'integer', Rule::in(\App\Billing\Vat::RATES)]], [], ['vat_rate' => 'НДС']);
            $contract = $save(DealContract::for($deal), $data, $request->user());

            return back()->with('toast', $contract->vat_rate ? 'ДКП: НДС '.$contract->vat_rate.' %' : 'ДКП без НДС');
        }
        // «Цена по ДКП» — только в форме ДКП собственника: у ПРАЙМ и Р.О.С. сумма — своей шторкой (`price`), без поля её не трогаем.
        $request->has('vehicle.price') && $request->merge(['vehicle' => array_merge((array) $request->input('vehicle'), ['price' => Money::rubles($request->input('vehicle.price')) ?: null])]);
        // Продавец вносится у ДКП (собственник по сканам) и собственник у ПРАЙМ (комитент по договору комиссии, 14.11.2026) —
        // если его вписали: пустые поля собственника (ещё не пришёл договор комиссии) цену и город сохранить не мешают;
        // собственник-организация (из договора комиссии) полями паспорта не правится.
        $prime = DealContract::for($deal)->form() === 'prime';
        $owner = $deal->isDkp() || ($prime && filled($request->input('seller.name')));
        $owner && PartyRules::squeeze($request, 'seller');
        $data = $request->validate(($owner ? PartyRules::passport('seller') : []) + ($prime ? ['commission_no' => ['nullable', 'string', 'max:40']] : []) + [
            'vehicle' => ['required', 'array'], 'vehicle.price' => ['nullable', 'integer', 'min:1'], 'vehicle.city' => ['nullable', 'string', 'max:80'],
        ] + collect(DealContract::VEHICLE)->keys()->mapWithKeys(fn ($k) => ["vehicle.{$k}" => ['nullable', 'string', 'max:40']])->all(),
            // Подписи полей ТС — те же, что в форме: «Кузов №», а не «vehicle.body_no» (07.10.2026).
            PartyRules::messages('seller'), ['seller.name' => $prime ? 'ФИО собственника' : 'ФИО продавца', 'commission_no' => 'номер договора комиссии', 'vehicle.price' => 'цена по ДКП', 'vehicle.city' => 'город договора']
                + collect(DealContract::VEHICLE)->mapWithKeys(fn ($label, $k) => ["vehicle.{$k}" => $label])->all());
        $save(DealContract::for($deal), $data, $request->user());

        return back()->with('toast', 'ДКП сохранён');
    }

    /**
     * «Заполнить договор» (04.12.2026, `x-deal.contract-gaps-sheet`; владелец: «удобный ввод недостающих данных прямо в ходе сделки…
     * вписать корректно, чтобы документ сформировался, и отправить»): всё, чего не хватает договору, одной формой — продавец, ПТС,
     * цена по ДКП, данные покупателя; дверь записи та же (`SaveDealContract`). Пустые поля ТС не затирают вписанное. `then=send` —
     * договор стал готов, и сразу «Отправить менеджеру» (`ShowToManager::contract`, с проверкой реквизитов `CheckBuyer::gate`).
     */
    public function fill(Request $request, Deal $deal, SaveDealContract $save, \App\Offers\Actions\ShowToManager $show)
    {
        abort_unless($request->user()->canEditDeals() && $deal->isLive() && $deal->hasContract(), 404);
        $contract = DealContract::for($deal);
        $rules = ['vehicle' => ['nullable', 'array'], 'vehicle.pts' => ['nullable', 'string', 'max:40'], 'vehicle.price' => ['nullable', 'integer', 'min:1']];
        if ($request->has('seller') && $deal->isDkp()) {
            PartyRules::squeeze($request, 'seller');
            $rules += PartyRules::passport('seller');
        }
        $buyer = $request->has('buyer') && $contract->buyer_user_id && $deal->holderEditable();
        if ($buyer) {
            PartyRules::squeeze($request);
            $rules += PartyRules::passport('buyer', files: DealContract::cardFiled($deal, null)) + ['buyer.phone' => ['nullable', 'string', 'max:200']];
        }
        $request->has('vehicle.price') && $request->merge(['vehicle' => array_merge((array) $request->input('vehicle'), ['price' => Money::rubles($request->input('vehicle.price')) ?: null])]);
        $data = $request->validate($rules, PartyRules::messages('seller') + PartyRules::messages(),
            ['seller.name' => 'ФИО продавца', 'buyer.name' => 'ФИО покупателя', 'buyer.phone' => 'телефон', 'vehicle.pts' => 'ПТС', 'vehicle.price' => 'цена по ДКП'] + PartyRules::buyerLabels());
        $vehicle = array_filter($data['vehicle'] ?? [], fn ($v) => $v !== null && $v !== '');
        unset($data['vehicle']);
        $vehicle && $data['vehicle'] = $vehicle;
        // Скан ещё читается — ждём только перед отправкой (как `afterCheck`): сохранить поля можно сразу.
        $buyer && $request->input('then') === 'send' && \App\Offers\Actions\CheckBuyer::ready($deal);
        $data && $save($contract, $data, $request->user());
        $buyer && \App\Offers\Actions\CheckBuyer::mark($deal->fresh(), $request->user());
        $fresh = $deal->fresh();
        $left = DealContract::for($fresh)->missing();
        if ($request->input('then') === 'send' && ! $left && $fresh->buyer_id) {
            \App\Offers\Actions\CheckBuyer::gate($fresh);
            $show->contract($fresh, $request->user());

            return back()->with('toast', 'Договор отправлен менеджеру');
        }

        return back()->with('toast', $left ? 'Сохранено, не хватает: '.implode(', ', $left) : 'Договор готов');
    }

    /**
     * Шторка «Счёт невозможно сформировать» (18.11.2026, `x-deal.invoice-gaps`): вид покупателя сегментом и поля счёта этого вида —
     * обязательными; «Сформировать без прописки» (`without_reg`) — отметка у договора, если физлицу не хватает одной прописки.
     * Дальше — та же дверь, что у данных покупателя (`SaveDealContract`).
     */
    public function invoiceData(Request $request, Deal $deal, SaveDealContract $save)
    {
        abort_unless($deal->isLive() && ($buyer = $deal->invoiceBuyer()) && $deal->contract, 404);
        $party = \App\Billing\Party::forUser($buyer);
        // Вид — из сегмента окна (18.11.2026, владелец: «указание типа покупателя, если его нет»), по умолчанию прежний.
        $was = match ($party->kind) { \App\Billing\PartyKind::Company => 'company', \App\Billing\PartyKind::Entrepreneur => 'ip', default => 'person' };
        $kind = in_array($request->input('buyer.kind'), ['person', 'ip', 'company'], true) ? $request->input('buyer.kind') : $was;
        $without = $kind === 'person' && $request->boolean('without_reg') && blank($request->input('buyer.reg_address'));
        // Обязательны поля счёта этого вида (`Party::invoiceGaps`), остальное — правилами общих полей покупателя.
        $need = match ($kind) {
            'company' => ['org' => 'название', 'inn' => 'ИНН', 'kpp' => 'КПП', 'legal_address' => 'юридический адрес'],
            'ip' => ['name' => 'ФИО', 'inn' => 'ИНН', 'ogrn' => 'ОГРНИП', 'legal_address' => 'адрес'],
            default => ['name' => 'ФИО'] + ($without ? [] : ['reg_address' => 'адрес прописки']),
        };
        $all = PartyRules::passport('buyer');
        $rules = [];
        foreach ($need as $k => $label) {
            $base = array_values(array_filter((array) ($all['buyer.'.$k] ?? ['string', 'max:255']), fn ($r) => ! is_string($r) || (! str_starts_with($r, 'required') && $r !== 'nullable')));
            $rules['buyer.'.$k] = ['required', ...$base];
        }
        PartyRules::squeeze($request);
        $data = $request->validate($rules, [], collect($need)->mapWithKeys(fn ($l, $k) => ['buyer.'.$k => $l])->all());
        $save($deal->contract, ['buyer' => ['kind' => $kind] + ($data['buyer'] ?? [])] + ($without ? ['invoice_without_reg' => true] : []), $request->user());
        \App\Offers\Actions\CheckBuyer::mark($deal->fresh(), $request->user());

        return back()->with('toast', $deal->fresh()->hasSaleInvoice() ? 'Счёт сформирован' : 'Данные покупателя сохранены');
    }

    /**
     * «Сформировать счёт» шторки `x-deal.invoice-gaps`, когда мешать нечему, а счёта за ТС нет (16.12.2026): счета сделки
     * пересчитываются той же дверью, что после любой правки (`SyncDealInvoices`). Ручного счёта за ТС больше нет (835137/2026:
     * «Ещё счёт» ставил 5 % ПРАЙМ при договоре комиссии без НДС и жил рядом с автоматическим). Не сформировался — словами, причина неизвестна — ещё и в лог.
     */
    public function syncInvoices(Request $request, Deal $deal, \App\Offers\Actions\SyncDealInvoices $sync)
    {
        abort_unless($request->user()->canEditDeals() && $deal->isLive() && $deal->moneyOpen(), 404);
        $sync($deal, $request->user());
        if ($deal->fresh()->hasSaleInvoice()) {
            return back()->with('toast', 'Счёт сформирован');
        }
        // Чего не хватает, называем словами (29.12.2026, Tenet BKS-26-997035: не было адреса покупателя, а ошибка звала разбираться).
        $fresh = $deal->fresh();
        if ($gaps = $fresh->invoiceBlockers()) {
            return back()->withErrors(['invoice' => 'Счёт не сформирован, не указано: '.mb_strtolower(implode(', ', $gaps))]);
        }
        \Illuminate\Support\Facades\Log::warning('Счёт за ТС не сформировался', ['deal' => $deal->id, 'gap' => $fresh->invoiceGap()]);

        return back()->withErrors(['invoice' => 'Счёт не сформировался, нужно написать разработчику']);
    }

    /**
     * «Всё верно, отправить» шторки проверки реквизитов (`x-deal.buyer-check`, 26.11.2026): данные сохранены и проверены — сразу то,
     * ради чего проверяли: счёт (`invoice:N`), счёт и ссылку (`bills`), договор (`contract`) или письмо поставщику с реквизитами
     * (`letter` — окно письма на той же странице). Ничего — null.
     */
    private function afterCheck(Request $request, Deal $deal)
    {
        $then = (string) $request->input('then');
        $show = app(\App\Offers\Actions\ShowToManager::class);

        return match (true) {
            str_starts_with($then, 'invoice:') => (function () use ($request, $deal, $then, $show) {
                $invoice = \App\Billing\Invoice::where('deal_id', $deal->id)->findOrFail((int) substr($then, 8));
                // Сохранение данных перевыставило счёт (сменилась сторона или сумма) — отправить новый того же вида.
                if ($invoice->state === \App\Billing\InvoiceState::Void) {
                    $invoice = $deal->issuedInvoices()->where('kind', $invoice->kind)->where('state', \App\Billing\InvoiceState::Issued)->whereNull('shown_at')->latest('id')->firstOrFail();
                }
                $show->invoice($deal, $invoice, $request->user());

                return back()->with('toast', 'Реквизиты проверены. '.\App\Billing\PayOffer::sent($invoice->fresh()));
            })(),
            $then === 'bills' => (function () use ($request, $deal) {
                $this->sendBills($request, $deal, app(\App\Offers\Actions\ShowToManager::class));

                return back()->with('toast', 'Реквизиты проверены, счёт у менеджера');
            })(),
            $then === 'contract' && $deal->hasContract() => (function () use ($request, $deal, $show) {
                $show->contract($deal, $request->user());

                return back()->with('toast', 'Реквизиты проверены, договор отправлен менеджеру');
            })(),
            $then === 'letter' && ($url = $deal->offer?->vendorLetterUrl()) !== null => back()->with('letters', $url)->with('toast', 'Реквизиты проверены'),
            // «Отправить реквизиты» из данных покупателя (30.11.2026) — письмо поставщику шаблоном реквизитов, на любом шаге.
            $then === 'requisites' && ($url = $deal->requisitesLetterUrl()) !== null => (function () use ($request, $deal, $url) {
                // Где выбирают «Р.О.С. или покупатель» — отсюда это выбор покупателя, схема железно (`ChooseRequisites`, 12.12.2026).
                \App\Offers\Actions\ChooseRequisites::offers($deal) && app(\App\Offers\Actions\ChooseRequisites::class)($deal, 'buyer', $request->user());

                return back()->with('letters', $url)->with('toast', 'Реквизиты проверены');
            })(),
            default => null,
        };
    }

    public function show(Request $request, Deal $deal, EditContract $edit)
    {
        abort_unless($deal->hasContract(), 404);
        // «Исправить договор» → «Скачать Word» (`?edit=1`, 19.11.2026): номер договора выдаётся сейчас (`EditContract::word`), чтобы в
        // исправленном файле он уже стоял. Предзагрузку (наведение мыши, `Sec-Purpose: prefetch`) номер не трогает.
        if ($request->boolean('edit') && str_ends_with($request->path(), '.docx') && ! self::prefetch($request) && $request->user()->canEditDeals()
            && EditContract::allows($deal)) {
            $edit->word($deal, $request->user());
            $deal = $deal->fresh();
        }

        return self::file($deal, match (true) {
            str_ends_with($request->path(), '.pdf') => 'pdf',
            str_ends_with($request->path(), '.docx') => 'docx',
            default => 'html',
        });
    }

    /** Приложить исправленный договор (Word или PDF). */
    public function edited(Request $request, Deal $deal, EditContract $edit, \App\Offers\Actions\ShowToManager $show)
    {
        abort_unless($request->user()->canEditDeals(), 404);
        $file = $request->validate(['file' => ['required', 'file', 'max:20480']],
            ['file.required' => 'Заполненный договор не выбран', 'file.max' => 'Файл больше 20 МБ'])['file'];
        $edit->attach($deal, $file, $request->user());
        // «Сохранить и отправить» (23.11.2026, владелец): приложенный сразу менеджеру — той же дверью, что «Отправить менеджеру».
        if ($request->boolean('send') && $deal->buyer_id) {
            $show->contract($deal->fresh(), $request->user());

            return back()->with('toast', 'Договор заполнен и отправлен менеджеру');
        }

        return back()->with('toast', 'Заполненный договор приложен');
    }

    /** «Вернуть сформированный»: исправленный убран, договор снова из данных сделки. */
    public function unedit(Request $request, Deal $deal, EditContract $edit)
    {
        abort_unless($request->user()->canEditDeals(), 404);
        $edit->revert($deal, $request->user());

        return back()->with('toast', 'Заполненный договор удалён');
    }

    /**
     * Договор файлом — одна дверь CRM и кабинета менеджера (19.11.2026): `pdf`, `docx` или `html` (уводит на PDF). Есть
     * исправленный (`ContractEdit`) — отдаётся он: PDF — его PDF, Word — сам файл (приложили PDF — Word нет). Иначе — собранный из
     * данных сделки сейчас (`Offers\Dkp\Contract`, 18.12.2026): Word — сборщиком, PDF — LibreOffice из того же Word. Пустой бланк
     * прямой сделки (`DealContract::isTemplate`) — «Шаблон договора и акта».
     */
    public static function file(Deal $deal, string $format, bool $attachment = false)
    {
        // Вид из окна скачивания (`x-deal.dkp-options`). Без выбора: Word — умолчание приложения, PDF — с линиями, это просмотр.
        $on = self::options(request()->getPathInfo());
        $marks = request()->boolean('marks', $on['marks']);
        $lines = request()->boolean('lines', $format === 'pdf' || $on['lines']);
        // Страницы печати больше нет: договор — Word, его PDF и открывают.
        if ($format === 'html') {
            return redirect(request()->getPathInfo().'.pdf');
        }
        $contract = DealContract::for($deal);
        $name = $contract->isTemplate() ? 'Шаблон договора и акта' : preg_replace('/\.pdf$/', '', (new DkpDocument($contract))->fileName());
        if (! $contract->blank() && ContractEdit::has($deal)) {
            $media = $format === 'docx' ? (ContractEdit::hasWord($deal) ? ContractEdit::original($deal) : null) : ContractEdit::pdf($deal);
            abort_if($media === null, 404);
            $ext = strtolower(pathinfo($media->file_name, PATHINFO_EXTENSION));

            return self::download((string) stream_get_contents($media->stream()), $name.'.'.$ext, $media->mime_type ?: 'application/octet-stream', $attachment || $format === 'docx');
        }

        if ($format === 'docx') {
            return self::download(Contract::docx($deal, $marks, $lines), $name.'.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', true);
        }
        // PDF — через LibreOffice; не отработал (завис, нет в окружении, очередь сборок не дождалась) — словами, а не 500: Word при
        // этом скачивается.
        try {
            $pdf = Contract::pdf($deal, $lines);
        } catch (\RuntimeException|LockTimeoutException $e) {
            report($e);
            abort(503, 'PDF не сформировался, можно скачать Word');
        }

        return self::download($pdf, $name.'.pdf', 'application/pdf', $attachment);
    }

    /**
     * Жёлтое и подчёркивания по умолчанию (22.12.2026, владелец): сотрудники CRM просят чистый договор, менеджеры на сайте — с
     * выделением и линиями. `$path` — адрес договора: в CRM он под `/work`.
     *
     * @return array{marks: bool, lines: bool}
     */
    public static function options(string $path): array
    {
        $site = ! str_starts_with($path, '/work/');

        return ['marks' => $site, 'lines' => $site];
    }

    private static function prefetch(Request $request): bool
    {
        return str_contains(strtolower((string) ($request->header('Sec-Purpose') ?? $request->header('X-Sec-Purpose') ?? $request->header('Purpose'))), 'prefetch');
    }

    private static function download(string $bytes, string $name, string $mime, bool $attachment)
    {
        return response($bytes, 200, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => ($attachment ? 'attachment' : 'inline').'; filename="'.Str::ascii($name).'"; filename*=UTF-8\'\''.rawurlencode($name)]);
    }
}

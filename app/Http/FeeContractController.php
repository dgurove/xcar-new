<?php

namespace App\Http;

use App\Billing\Actions\IssueFeeContract;
use App\Billing\Documents\FeeActPdf;
use App\Billing\Invoice;
use App\Billing\PartyRules;
use App\Billing\PayOffer;
use App\Offers\Actions\ShowToManager;
use App\Offers\Deal;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Подбор счётом-договором (27.12.2026, `IssueFeeContract`): выставить, перейти на ссылку, акт — одни на CRM, XCAR Pay и страницу
 * сделки менеджера.
 */
class FeeContractController
{
    public function issue(Request $request, Deal $deal, Invoice $invoice, IssueFeeContract $issue)
    {
        $this->guard($request, $deal, $invoice);
        PartyRules::squeeze($request, 'gap');
        $request->merge(['inn' => preg_replace('/[\s\-]+/u', '', (string) $request->input('inn')) ?: null]);
        $data = $request->validate([
            'payer' => ['required', 'string', 'regex:/^(new|party:\d+)$/'],
            'extra' => ['nullable', 'integer'],
            'inn' => ['exclude_unless:payer,new', 'required', 'regex:/^\d{10}(\d{2})?$/'],
            'card' => ['exclude_unless:payer,new', 'nullable', 'file', 'max:20480', 'mimes:pdf,doc,docx,rtf,odt,jpg,jpeg,png,heic'],
            'gap' => ['nullable', 'array'],
            'gap.name' => ['nullable', 'string', 'max:200'], 'gap.inn' => ['nullable', 'regex:/^\d{10}(\d{2})?$/'],
            'gap.ogrn' => ['nullable', 'regex:/^\d{13}(\d{2})?$/'], 'gap.kpp' => ['nullable', 'regex:/^\d{9}$/'],
            'gap.legal_address' => ['nullable', 'string', 'max:255'],
        ], ['payer.required' => 'Кто платит?', 'inn.required' => 'Нужен ИНН', 'inn.regex' => 'В ИНН 10 или 12 цифр', 'gap.inn.regex' => 'В ИНН 10 или 12 цифр',
            'gap.ogrn.regex' => 'В ОГРН 13 цифр, в ОГРНИП 15', 'gap.kpp.regex' => 'В КПП 9 цифр', 'card.mimes' => 'Подойдёт PDF, Word или фото', 'card.max' => 'Файл больше 20 МБ']);
        if ($why = IssueFeeContract::blocked($invoice)) {
            throw ValidationException::withMessages(['payer' => $why]);
        }
        $party = $issue->party($deal, $request->user(), $data, $this->extra($request, $invoice));
        // Не хватает данных — та же шторка, заказчик выбран, недостающее полями.
        if ($party->invoiceGaps()) {
            $request->session()->put('fee-party:'.$invoice->id, $party->id);

            return back()->withInput(['fee_contract' => $invoice->id, 'payer' => 'party:'.$party->id])
                ->withErrors(['payer' => 'Осталось заполнить данные плательщика']);
        }
        $done = $issue($invoice, $request->user(), $party);
        $request->session()->forget('fee-party:'.$invoice->id);

        return back()->with('toast', $done->isShownToManager() ? PayOffer::invoiceName($done).' в чате' : 'Счёт-договор готов, номер встанет при отправке');
    }

    /** Выбрали «По ссылке», а выставлен счёт-договор: он гаснет сам. Менеджеру — сразу «Оплатить», сотруднику — ссылка в чат менеджеру. */
    public function link(Request $request, Deal $deal, Invoice $invoice, IssueFeeContract $issue, ShowToManager $show)
    {
        $this->guard($request, $deal, $invoice);
        $staff = $request->user()->id !== $deal->buyer_id;
        $fresh = $issue->toLink($invoice, $request->user(), tell: $staff);
        if ($staff && ! $fresh->shown_at && ! $deal->awaitsSupplier() && ! $deal->rewardBlocks()) {
            $show->invoice($deal, $fresh, $request->user());
            $fresh = $fresh->fresh();
        }
        $link = $fresh->openLink();

        // Менеджеру — сразу шторка оплаты, она и есть ответ.
        return ! $staff && $link ? back()->with('open-link', $link->id)
            : back()->with('toast', $staff && $fresh->shown_at ? 'Ссылка на оплату в чате' : 'Подбор по ссылке');
    }

    public function act(Request $request, Invoice $invoice)
    {
        $me = $request->user();
        abort_unless($invoice->deal_id && ($me->canEditDeals() || $invoice->isVisibleToManager($me)) && $invoice->hasFeeAct(), 404);

        return app(FeeActPdf::class)->response($invoice);
    }

    /** Заказчик, которого этот человек только что завёл в шторке этого счёта (данных не хватило). */
    public static function extra(Request $request, Invoice $invoice): ?int
    {
        return $request->session()->get('fee-party:'.$invoice->id);
    }

    private function guard(Request $request, Deal $deal, Invoice $invoice): void
    {
        abort_unless($invoice->deal_id === $deal->id && IssueFeeContract::allows($invoice, $request->user()), 404);
    }
}

{{-- «Отправить ссылку» на подбор (18.11.2026, владелец; до 08.12.2026 — «Выставить»: «„Выставить“ говорят про счёт»): ссылка уходит в чат менеджеру (`ShowToManager::toChat`), видна в сделке и сразу в
     буфере обмена (`issue_controller`). block — кнопкой во всю ширину (в «Продаже» и шторке шага), иначе — маленькой в строке.
     С «Беру в работу» (`Deal::feeOpen`, 11.12.2026, владелец: «оплатить уже могут сразу, как только подтвердили, что берут в работу»;
     с 05.12.2026 до того — после согласия поставщика), сервер — `DealContractController::issueInvoice`. --}}
@props(['deal', 'invoice', 'block' => false])
@if ($deal->buyer_id && $deal->feeOpen() && auth()->user()?->canEditDeals())
    <button type="button" {{ $attributes->class(['btn btn-accent', 'btn-s w-full gap-2' => $block, 'btn-xs' => ! $block]) }} data-controller="issue"
        data-issue-url-value="/work/deals/{{ $deal->id }}/invoices/{{ $invoice->id }}/issue" data-action="issue#issue">@if ($block)<x-ui.icon name="send" class="size-4"/>@endif{{ $block ? 'Отправить ссылку на оплату' : 'Отправить ссылку' }}</button>
@endif

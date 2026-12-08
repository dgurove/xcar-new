{{-- «Отправить ссылку» на подбор (18.11.2026, владелец; до 08.12.2026 — «Выставить»: «„Выставить“ говорят про счёт»): ссылка уходит в чат менеджеру (`ShowToManager::toChat`), видна в сделке и сразу в
     буфере обмена (`issue_controller`). block — кнопкой во всю ширину (в «Продаже» и шторке шага), иначе — маленькой в строке.
     Только когда поставщик согласовал (`Deal::buyerOpen`, 05.12.2026, владелец по «Оплатам» Макарова: «Выставить» стояло у сделок на
     «Письме о покупке»; «только после того, как поставщик согласовал»), сервер — `DealContractController::issueInvoice`. --}}
@props(['deal', 'invoice', 'block' => false])
@if ($deal->buyer_id && $deal->buyerOpen() && auth()->user()?->canEditDeals())
    <button type="button" {{ $attributes->class(['btn btn-accent', 'btn-s w-full gap-2' => $block, 'btn-xs' => ! $block]) }} data-controller="issue"
        data-issue-url-value="/work/deals/{{ $deal->id }}/invoices/{{ $invoice->id }}/issue" data-action="issue#issue">@if ($block)<x-ui.icon name="send" class="size-4"/>@endif{{ $block ? 'Отправить ссылку на оплату' : 'Отправить ссылку' }}</button>
@endif

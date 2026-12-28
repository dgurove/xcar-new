{{-- «Отправить ссылку» на подбор (18.11.2026, владелец; до 08.12.2026 — «Выставить»: «„Выставить“ говорят про счёт»): ссылка уходит в чат менеджеру (`ShowToManager::toChat`), видна в сделке и сразу в
     буфере обмена (`issue_controller`). block — кнопкой во всю ширину (в «Продаже» и шторке шага), иначе — маленькой в строке.
     Только когда поставщик согласовал (`Deal::awaitsSupplier`, 05.12.2026 и 11.12.2026, владелец: «пока поставщик не согласовал, ссылку на
     оплату вообще нет смысла выставлять»), сервер — `ShowToManager::invoice`. --}}
@props(['deal', 'invoice', 'block' => false, 'reward' => false])
{{-- Вознаграждение не назначено — ссылку не отправить (`ShowToManager::REWARD_FIRST`): `reward` — там, где на странице шторка денег
     сделки, кнопкой «Назначить» (`x-deal.reward-first`), в остальных местах кнопки нет. --}}
@if ($deal->buyer_id && ! $deal->awaitsSupplier() && auth()->user()?->canEditDeals() && \App\Offers\PriceTalk::settling($deal))
    @if ($reward || $block)<x-deal.price-hold :deal="$deal" :pill="! $block"/>@endif
@elseif ($deal->buyer_id && ! $deal->awaitsSupplier() && auth()->user()?->canEditDeals() && $deal->rewardBlocks())
    @if ($reward)<x-deal.reward-first :deal="$deal" :pill="! $block"/>@endif
@elseif ($deal->buyer_id && ! $deal->awaitsSupplier() && auth()->user()?->canEditDeals())
    <button type="button" {{ $attributes->class(['btn btn-accent', 'btn-s w-full gap-2' => $block, 'btn-xs' => ! $block]) }} data-controller="issue"
        data-issue-url-value="/work/deals/{{ $deal->id }}/invoices/{{ $invoice->id }}/issue" @if ($ask = \App\Offers\PriceTalk::sendWarning($deal)) data-issue-title-value="{{ \App\Offers\PriceTalk::UNSETTLED }}" data-issue-ask-value="{{ $ask }}" @endif data-action="issue#issue">@if ($block)<x-ui.icon name="send" class="size-4"/>@endif{{ $block ? 'Отправить ссылку на оплату' : 'Отправить ссылку' }}</button>
@endif

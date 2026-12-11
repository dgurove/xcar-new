{{-- Под сообщением площадки «Когда покупатель сможет подписать?» (`AskSigningTime`, `chat_messages.ask = signing`, 11.11.2026,
     владелец: «как „Берём?“ — кнопками в сообщении»): менеджеру, пока поставщик готовит договор и время не названо, — кнопка
     «Выбрать время» на шаг сделки (сетка «день × час», `x-deal.signing-slots`; владелец: «в сообщении просто кнопка»). Названо — строкой с галкой
     («Предварительный день», пока поставщик готовит договор, и менеджеру «Изменить день», 11.12.2026); сотруднику —
     то же без нажатия, а пока ждём — «Ждём ответа менеджера». --}}
@props(['chat', 'user' => null, 'readonly' => false])
@php
    use App\Offers\Signing;
    $deal = $chat->offer_id && $chat->user_id && ! $chat->manager_id
        ? \App\Offers\Deal::where('offer_id', $chat->offer_id)->where('buyer_id', $chat->user_id)->active()->latest('id')->first() : null;
    $manager = $user && $deal && $deal->buyer_id === $user->id && ! $readonly;
    $said = $deal ? ($deal->signing_at ? 'Записываем на '.Signing::short($deal->signing_at) : (($w = Signing::wishLine($deal)) ? 'Покупатель может '.$w : null)) : null;
    // Поставщик ещё готовит договор: день предварительный, его можно поменять (11.12.2026, менеджер: «выбрал понедельник, узнал, что не
    // окончательно, а переставить не может»).
    $preparing = $deal && ! $deal->signing_at && $deal->signsByAppointment() && Signing::asksTime($deal->offer?->position()?->stage?->loadMissing('exits.to.exits'));
    $asks = $preparing && ! $said;
    $href = $deal && $manager ? \App\Chats\Chat::carHref($deal->offer, $user, $deal->href().'#step') : null;
@endphp
@if ($deal)
    <div class="msg-step">
        @if ($said)
            <p class="msg-step-done !items-start"><x-ui.icon name="check" class="mt-0.5 size-4 shrink-0"/>@if ($deal->signing_at)<span class="min-w-0">{{ $said }}</span>@else<x-deal.signing-wish-lines :deal="$deal" :title="$preparing ? 'Предварительный день' : 'Покупатель может'"/>@endif</p>
            @if ($preparing && $manager)
                <a href="{{ $href }}" class="btn btn-quiet btn-block msg-step-out" {!! \App\Chats\Chat::sheetAttrs($deal->offer) !!}>Изменить день</a>
            @endif
        @elseif (! $deal->signing_at && ! $deal->signsByAppointment() && ($city = $deal->signingCity?->name))
            {{-- Город сменили на не Москву (11.12.2026): дня нет — что вместо него. --}}
            <p class="msg-step-done !items-start"><x-ui.icon name="check" class="mt-0.5 size-4 shrink-0"/><span class="min-w-0">Подписание {{ \App\Offers\Actions\SkipSigningBooking::in($city) }}, без записи</span></p>
        @elseif ($asks && $manager)
            <a href="{{ $href }}" class="btn btn-accent btn-block msg-step-out" {!! \App\Chats\Chat::sheetAttrs($deal->offer) !!}>Выбрать день</a>
        @elseif ($asks)
            <div class="msg-step-off"><span>Ждём ответа менеджера</span></div>
        @endif
    </div>
@endif

{{-- «Что нужно» шага договора (01.12.2026, владелец про шаг «Подписанный договор»: «лютейшее месиво — договор, собственник, „Ждём
     менеджера“, файл, заморозка в одну кучу»; выбрал вариант В). Вместо `x-deal.contract-step` — пункты с отметками
     (`x-route.step-check`), в каждом те же куски, что в «Деньгах»:
     - «Договор купли-продажи» — наш договор (`x-deal.contract-doc`: скачать, «Отправить менеджеру», «Отозвать») или чего не хватает
       (`x-deal.contract-gaps-sheet`, строки `x-deal.contract-gaps`);
     - «Подписанный договор» — что прислал менеджер, каждым файлом (`x-route.manager-file`, «Не тот файл…»), «Приложить за менеджера»;
       прислал, а шаг ещё ждёт — «пришёл, проверьте»;
     - «Покупатель» и «Собственник» — значением под подписью (`x-deal.contract bare`, `x-deal.owner`).
     С 05.12.2026 (вид В3) подписей над строками нет: состояние — второй строкой самой строки (`note`), «Собственник» — под значением. --}}
@props(['deal', 'waiting' => false, 'signed' => true])
@php
    use App\Offers\DealContract;
    use App\Offers\Documents\SignedContractPdf;
    $canEdit = (bool) auth()->user()?->canEditDeals();
    $files = SignedContractPdf::files($deal);
    $hasSigned = $files->isNotEmpty();
    $contract = DealContract::for($deal)->loadMissing(['seller', 'buyer.party']);
    $ready = $contract->sendable();
    $word = $deal->hasContract() ? DealContract::word($deal, $contract, false) : null;
    $mark = fn (?string $tone) => match ($tone) { 'ok' => 'ok', 'bad' => 'need', default => 'wait' };
    $tone = fn (?string $tone) => match ($tone) { 'ok' => 'ok', 'bad' => 'need', default => 'muted' };
    $buyer = $contract->buyer;
    $buyerReady = (bool) $buyer?->party?->readyAsBuyer();
    $owner = \App\Offers\Actions\SetDealOwner::allows($deal);
    $ownerReady = $contract->ownerReady();
    $base = '/work/deals/'.$deal->id;
    // Менеджера нет (гараж «Себе», 13.12.2026) — договор прикладываем сами, без «от менеджера» и «за менеджера».
    $self = $deal->noManager();
@endphp
<div {{ $attributes->class('step-checks') }}>
    @if ($deal->hasContract())
        <x-route.step-check :mark="$mark($word[1] ?? null)" label="Наш договор" :state="$word[0] ?? null">
            <div class="list">
                @if ($ready)
                    <x-deal.contract-doc :deal="$deal" :calm="$hasSigned" :note="$word[0] ?? null" :note-tone="$tone($word[1] ?? null)"/>
                @elseif ($canEdit && $deal->isActive())
                    <x-deal.contract-gaps-sheet :deal="$deal" :note="$word[0] ?? 'нужны данные'" :note-tone="$tone($word[1] ?? 'bad')"/>
                @endif
                @unless ($canEdit && $deal->isActive() && ! $ready)<x-deal.contract-gaps :deal="$deal" :price-row="true"/>@endunless
            </div>
        </x-route.step-check>
    @endif
    {{-- Ждём его от менеджера — он в секции хода (`x-route.path`, `signed` false). --}}
    @if ($signed)
        <x-route.step-check :mark="! $hasSigned ? 'wait' : ($waiting ? 'check' : 'ok')" label="Подписанный договор" :row="! $hasSigned" :state="$self ? 'нужно приложить' : 'ждём от менеджера'">
            @foreach ($files as $f)<x-route.manager-file :media="$f" :deal="$deal" :note="$loop->first && $waiting ? 'пришёл, проверить' : null" note-tone="ok"/>@endforeach
            @if ($files->count() > 1)<a href="{{ $base }}/signed-contract.pdf" target="_blank" class="step-check-link step-check-link--plain" data-doc="pdf" data-doc-name="Подписанный договор">Открыть одним PDF</a>@endif
            @if ($canEdit)
                {{-- «Приложить за менеджера» — серой кнопкой со скрепкой, как у документа об оплате (05.12.2026, владелец: лаймовый «+» «выглядит как кнопка», «со скрепкой делали»). --}}
                <div class="claim-acts"><x-deal.attach-signed :deal="$deal" :base="$base" button="btn btn-s btn-quiet gap-2">
                    <x-slot:trigger><x-ui.icon name="attach" class="size-4"/>{{ $self ? ($hasSigned ? 'Приложить ещё' : 'Приложить') : ($hasSigned ? 'Приложить ещё за менеджера' : 'Приложить за менеджера') }}</x-slot:trigger>
                </x-deal.attach-signed></div>
            @endif
        </x-route.step-check>
    @endif
    {{-- Бланку прямой сделки покупатель не нужен (`DealContract::blank`), но внести его можно (18.12.2026, менеджер: «почему там нельзя
         паспорт загрузить того, на кого договор будет?»; владелец: «покупатель по желанию») — строкой без красного, бланк тот же. --}}
    @if ($deal->hasContract() && $contract->blank() && $deal->isLive() && ($buyer || (! $hasSigned && ! $deal->contractSigned())))
        <x-route.step-check :mark="$buyerReady ? 'ok' : 'wait'" label="Покупатель" :state="$buyer ? ($buyerReady ? null : ($buyer->party?->gapWord() ?? 'нужны данные')) : 'не обязательно'">
            <x-deal.buyer :deal="$deal" capped :note="$buyer ? ($buyerReady ? 'покупатель, данные есть' : 'покупатель, '.($buyer->party?->gapWord() ?? 'нужны данные')) : 'не обязательно'" note-tone="muted"/>
        </x-route.step-check>
    @elseif ($deal->hasContract() && ! $contract->blank())
        <x-route.step-check :mark="$buyerReady ? 'ok' : 'need'" label="Покупатель" :state="$buyer ? ($buyerReady ? null : ($buyer->party?->gapWord() ?? 'нужны данные')) : 'не выбран'">
            <x-deal.contract :deal="$deal" bare :doc-row="false" capped :note="$buyer ? ($buyerReady ? 'покупатель, данные есть' : 'покупатель, '.($buyer->party?->gapWord() ?? 'нужны данные')) : 'не выбран'" :note-tone="$buyerReady ? 'muted' : 'need'"/>
        </x-route.step-check>
    @endif
    @if ($owner)
        <x-route.step-check :mark="$ownerReady ? 'ok' : 'need'" label="Собственник" :state="$ownerReady ? null : 'нет данных'">
            <div class="list step-check-bare"><x-deal.owner :deal="$deal" :editable="$canEdit" note/></div>
        </x-route.step-check>
    @endif
</div>

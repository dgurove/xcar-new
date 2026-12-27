{{-- Готовый договор строкой документа (16.11.2026, владелец: «договор над „Подписанным договором“»): в «Продаже» CRM — сразу над
     ним (`x-deal.money`), в окне документов — в карточке «Договор» (`x-deal.contract`). Только готовый (15.11.2026, владелец:
     «ЗАЧЕМ мы показываем договор, если он НЕ ГОТОВ»): чего не хватает — строками `x-deal.contract-gaps`.
     Вариант Б (19.11.2026, владелец выбрал из макетов):
     - договор — значком Word (он и есть исходник для правки), скачивание спрашивает формат: Word или PDF (`x-deal.dkp-download`);
     - не отправлен — под строкой «Заполнить…» главной и «Отправить как есть» второй (19.11.2026, владелец: «желательно, чтобы
       заполняли, а не в сыром виде отправляли»): шторка «Заполнить договор» — 1) скачать Word (с номером договора,
       `dkp.docx?edit=1`), 2) приложить заполненный (`EditContract`);
     - приложен заполненный — метка «заполнен», справа корзина «Удалить заполненный» (до 26.11.2026 — ↶), под строкой одна «Отправить менеджеру»;
       данные сделки поменялись после правки — красным (`ContractEdit::stale`);
     - отправлен — под строкой «Приложить подписанный» | «Отозвать» (`ShowToManager::recallContract`, заполненный файл убирает); отправлен ли — словом подписи
       «Договор» (`x-deal.doc-cap` в `x-deal.money`).
     `attach` — «Приложить подписанный» кнопкой (19.11.2026; прежде скрепкой справа). `note` — состояние второй строкой (пункт шага). --}}
{{-- lead — договор в текущем шаге оплаты (`x-deal.send-task`, 22.12.2026): «Продажа» ниже его строку не повторяет; calm — не дело шага:
     кнопки серые, лаймовая в шаге одна. --}}
@props(['deal', 'attach' => false, 'note' => null, 'noteTone' => 'muted', 'lead' => false, 'calm' => false])
@php
    use App\Offers\ContractEdit;
    $contract = \App\Offers\DealContract::for($deal);
    $doc = new \App\Offers\DkpDocument($contract);
    $base = '/work/deals/'.$deal->id;
    // Бланк прямой сделки (`DealContract::blank`) открыт менеджеру всегда: ни «Отправить», ни «Отозвать», и заполненного
    // сотрудником варианта у него нет — сверять с данными сделки нечего.
    $blank = $contract->blank();
    $edited = ! $blank && ContractEdit::has($deal);
    $original = $edited ? ContractEdit::original($deal) : null;
    $isPdf = $original && ContractEdit::isPdf($original);
    $stale = $edited && ContractEdit::stale($deal);
    $sent = $contract->shown_at !== null || $blank;
    $staff = (bool) auth()->user()?->canEditDeals();
    $canAttach = $attach && \App\Offers\Actions\AttachSignedContract::allows($deal);
    $canEdit = $staff && ! $blank && $deal->buyer_id && \App\Offers\Actions\EditContract::allows($deal);
    $canRecall = $staff && ! $blank && $deal->buyer_id && $sent && \App\Offers\Actions\ShowToManager::canRecallContract($deal);
    $title = $contract->isTemplate() ? 'Шаблон договора и акта' : 'Договор'.($doc->number() ? ' № '.$doc->number() : ' купли-продажи');
    $name = preg_replace('/\.pdf$/', '', $doc->fileName());
    $sheet = 'contract-edit-'.$deal->id;
    $leads = request()->attributes->get('contract-doc-lead', []);
    $repeat = ! $lead && isset($leads[$deal->id]);
    if ($lead) {
        request()->attributes->set('contract-doc-lead', $leads + [$deal->id => true]);
    }
    $accent = $calm ? 'btn-quiet' : 'btn-accent';
@endphp
@if (! $repeat && ($edited || ! $contract->missing()))
    <div class="contents">
        <x-deal.doc-row :href="$base.'/dkp.pdf'" :title="$title" :name="$isPdf ? 'dkp.pdf' : 'dkp.docx'" :bytes="$original?->size" :file="$name.'.pdf'" id="dkp-row-{{ $deal->id }}">
            {{-- Отправлен ли — словом подписи «Договор» над блоком (`x-deal.doc-cap`, 19.11.2026); здесь — только свойство файла. --}}
            {{-- Состояние пункта шага пути («у менеджера», «не отправлен»), 05.12.2026 — вид В3. --}}
            {{-- «наш» — что договор собрали мы, а не приложил менеджер (11.12.2026, как у черновика `x-deal.contract-gaps-sheet`). --}}
            {{-- Одним элементом: подстрока — flex с промежутком, и «наш», «, » и состояние расходились пробелами. У бланка «наш» не
                 нужен — заголовок и так «Шаблон договора». --}}
            @if ($blank)
                @if ($note)<span class="step-check-state--{{ $noteTone }}">{{ $note }}</span>@endif
            @else
                <span>наш@if ($note), <span class="step-check-state--{{ $noteTone }}">{{ $note }}</span>@endif</span>
            @endif
            @if ($edited)<span class="tag">заполнен</span>@endif
            @if ($stale)<span class="text-danger">данные сделки менялись после заполнения</span>@endif
            <x-slot:dl><x-deal.dkp-download :deal="$deal" :base="$base" :name="$name" :word="! $isPdf"/></x-slot:dl>
            @if ($edited && ! $sent && $staff)
                <x-slot:acts>
                    @if ($edited && ! $sent && $staff)
                        <form method="post" action="{{ $base }}/contract/edited" class="contents" data-turbo-confirm="Удалить заполненный договор? Договор снова соберётся из данных сделки">
                            @csrf @method('DELETE')
                            {{-- Корзина, а не ↶ (26.11.2026, владелец: стрелку «Вернуть сформированный» не находили, Лиза искала, как убрать паспорт). --}}
                            <button type="submit" class="btn btn-ghost btn-s px-1.5 text-ink-muted" title="Удалить заполненный" aria-label="Удалить заполненный"><x-ui.icon name="delete" class="size-5"/></button>
                        </form>
                    @endif
                </x-slot:acts>
            @endif
        </x-deal.doc-row>
        {{-- Не отправлен — выбор под строкой: главная «Заполнить…» (через Word), второй — как есть. Заполненный — одна лаймовая
             «Отправить менеджеру». --}}
        @if (! $sent && $staff && $deal->viaSupplier() && ! $deal->buyer_id)
            {{-- Сделка через поставщика (30.11.2026): договор — поставщику письмом вместе со счётом (`x-deal.send-row`). --}}
            <div class="send-under send-pair">
                @if ($canEdit && ! $edited)
                    <button type="button" class="btn btn-quiet btn-s gap-2" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $sheet }}:open"><x-ui.icon name="edit" class="size-4"/>Заполнить…</button>
                @endif
                <button type="button" class="btn btn-accent btn-s gap-2" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/work/mail/new?offer={{ $deal->offer->number }}&deal_docs=1"><x-ui.icon name="send" class="size-4"/>Отправить поставщику</button>
            </div>
        @elseif (! $sent && $staff && $deal->buyer_id)
            <div class="send-under send-pair">
                @if ($canEdit && ! $edited)
                    <button type="button" class="btn {{ $accent }} btn-s gap-2" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $sheet }}:open"><x-ui.icon name="edit" class="size-4"/>Заполнить…</button>
                @endif
                {{-- Поставщик не согласовал — отправлять рано (11.12.2026, `Deal::awaitsSupplier`): слово — у подписи «Договор». --}}
                {{-- Реквизиты покупателя не проверены — «Проверить и отправить» (26.11.2026, `x-deal.buyer-check`). --}}
                @if ($deal->awaitsSupplier())
                @elseif ($deal->rewardBlocks())
                    <x-deal.reward-first :deal="$deal"/>
                @elseif ($deal->contract?->needsBuyerCheck())
                    <x-deal.buyer-check :deal="$deal" then="contract" label="Отправить менеджеру" @class(['btn-quiet' => $calm || ($canEdit && ! $edited)])/>
                @else
                <form method="post" action="{{ $base }}/contract/show" class="contents">
                    @csrf
                    <button type="submit" @class(['btn btn-s gap-2', 'btn-quiet' => $calm || ($canEdit && ! $edited), 'btn-accent' => ! $calm && ! ($canEdit && ! $edited)])><x-ui.icon name="send" class="size-4"/>{{ $edited || ! $canEdit ? 'Отправить менеджеру' : 'Отправить как есть' }}</button>
                </form>
                @endif
            </div>
        @endif
        {{-- Подписанный — кнопкой словами, а не скрепкой в строке (19.11.2026, владелец: «тупо иконка скрепки — непонятно»): до отправки —
             серой во всю ширину под выбором (подписали вне системы), после — лаймовой рядом с «Отозвать». «Отозвать» — по своей
             ширине, остальное — подписанному: поровну на телефоне «Приложить подписанный» вылезал за кнопку (23.11.2026). --}}
        @if (! $sent && $canAttach && $staff)
            <div class="send-under"><x-deal.attach-signed :deal="$deal" :base="$base"/></div>
        @elseif ($sent && ($canAttach || $canRecall))
            <div class="send-under send-pair">
                @if ($canAttach)<x-deal.attach-signed :deal="$deal" :base="$base" label="Приложить подписанный" primary/>@endif
                @if ($canRecall)
                    <form method="post" action="{{ $base }}/contract/recall" class="contents" data-turbo-confirm="Отозвать {{ mb_strtolower(mb_substr($title, 0, 1)).mb_substr($title, 1) }}? Менеджер перестанет его видеть{{ $edited ? ', заполненный файл удалится' : '' }}">
                        @csrf
                        {{-- Одна — во всю ширину, как кнопки шага; рядом с «Приложить подписанный» — по своей ширине. --}}
                        <button type="submit" @class(['btn btn-quiet btn-s', '!flex-none !px-4' => $canAttach])>Отозвать</button>
                    </form>
                @endif
            </div>
        @endif
        @if ($canEdit)<x-deal.contract-fill-sheet :id="$sheet" :base="$base" :name="$name"/>@endif
    </div>
@endif

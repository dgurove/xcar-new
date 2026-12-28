{{-- Поля письма редактора в окне писем (compose-frame) — письмо пишется только окном (28.10.2026). --}}
@csrf
@if ($parent)<input type="hidden" name="parent" value="{{ $parent->id }}">@endif
@if ($thread)<input type="hidden" name="thread" value="{{ $thread->id }}">@endif
@if ($offer)<input type="hidden" name="offer" value="{{ $offer->id }}">@endif
{{-- Шаблон, по которому писали: письмо шага, ушедшее раньше шага, засчитается при входе на него (`MarkSupplierLetter::early`). --}}
@if ($offer && ctype_digit((string) request()->query('template')))<input type="hidden" name="template" value="{{ request()->query('template') }}">@endif
{{-- Реквизиты покупателя в письме не проверены — «Вы уверены?» на «Отправить», а не запрет (01.12.2026, владелец: «бесит»;
     `CheckBuyer::letterNeedsCheck`, согласие `buyer_ok` засчитывает проверку отправившему). --}}
@php $buyerUnchecked = $offer && \App\Offers\Actions\CheckBuyer::letterNeedsCheck($offer, request()->query('template') ?? old('template')); @endphp
@if ($buyerUnchecked)<input type="hidden" name="buyer_ok" value="1">@endif
{{-- «Подтверждаем актуальность» — «Вы уверены?» на «Отправить» (07.12.2026, начальник; `Warnings::CONFIRM_PURCHASE`). Письмо о покупке
     («Выражаем интерес»), а по машине оно уже уходило, — сразу ошибкой: второе не уйдёт (`Offers\InterestLetter`). --}}
@php
    $sendWarn = collect([
        $offer && \App\Offers\Warnings::confirmsPurchase(request()->query('template') ?? old('template')) ? \App\Offers\Warnings::CONFIRM_PURCHASE : null,
        $buyerUnchecked ? \App\Offers\Warnings::BUYER_UNCHECKED : null,
    ])->filter()->implode("\n\n");
    $interestRepeat = $offer && ! $errors->any() && \App\Offers\InterestLetter::isTemplate(request()->query('template')) ? \App\Offers\InterestLetter::blockError($offer) : null;
@endphp
@if ($vehicle ?? null)<input type="hidden" name="vehicle" value="{{ $vehicle->id }}">@endif
@if ($invoice ?? null)<input type="hidden" name="invoice" value="{{ $invoice->id }}">@endif
@if ($report ?? null)<input type="hidden" name="report" value="{{ $report }}">@endif
{{-- Живой документ месяца: отправка фиксирует его (`MailController::send` → `FixClosingDocument`), файлы черновика меняются на записанные. --}}
@if ($closingThread ?? null)<input type="hidden" name="closing_thread" value="{{ $closingThread }}">@endif
@if ($closing ?? null)
    <input type="hidden" name="closing" value="{{ $closing }}">
    @if ($closingReplaces ?? null)<input type="hidden" name="closing_replaces" value="{{ $closingReplaces }}">@endif
    <input type="hidden" name="closing_label" value="{{ old('closing_label', $closingLabel ?? '') }}">
    <input type="hidden" name="closing_send" value="{{ old('closing_send', $closingSend ?? 'both') }}">
    @if (old('closing_accountant', $closingAccountant ?? false))<input type="hidden" name="closing_accountant" value="1">@endif
    {{-- На сверку: документ не записывается, отправка закрепляет за ним номер и дату акта (`ClosingText::reserve`). --}}
    @if (old('closing_review', $closingReview ?? false))<input type="hidden" name="closing_review" value="1">@endif
    @foreach (old('closing_files', $closingFiles ?? []) as $f)<input type="hidden" name="closing_files[]" value="{{ $f }}">@endforeach
@endif
<input type="hidden" name="retry" value="{{ request()->getRequestUri() }}">
{{-- Неудачное письмо этого редактора — повторная отправка его заменяет (`DropFailed`); ставит `compose_send_controller`. --}}
<input type="hidden" name="replaces" value="" data-compose-send-target="replaces">
@if ($then ?? null)<input type="hidden" name="then" value="{{ $then }}">@endif
{{-- «Запланировать» (27.11.2026, `Offers\PlannedLetters`): письмо уйдёт само по «Беру в работу». --}}
@if ($plan ?? null)<input type="hidden" name="plan" value="{{ $plan }}">@endif
{{-- «Отказаться и написать поставщику…» (03.12.2026, `RefuseDeal::drop`): письмо ушло — сделка отменена с причиной, машина в «Архив». --}}
@if ($refuse ?? null)
<input type="hidden" name="refuse_drop" value="1">
@foreach (['why', 'note', 'say'] as $k)
    @if (filled(old('refuse.'.$k, $refuse[$k] ?? null)))
        <input type="hidden" name="refuse[{{ $k }}]" value="{{ old('refuse.'.$k, $refuse[$k]) }}">
    @endif
@endforeach
@endif
{{-- Заявка поставщику: сделки её файла — отправили письмо, они идут дальше «Заявка отправлена». --}}
@if ($requestDeals ?? null)<input type="hidden" name="request_deals" value="{{ old('request_deals', $requestDeals) }}">@endif
{{-- Письмо поставщику о вывозе (`Logistics\PickupLetters`): ушло — дело вывоза закрыто. --}}
@if ($pickupLetter ?? null)<input type="hidden" name="pickup_letter" value="{{ old('pickup_letter', $pickupLetter) }}">@endif
@if ($nudgeKind ?? null)<input type="hidden" name="nudge" value="{{ old('nudge', $nudgeKind) }}">@endif
{{-- Доложенный документ об оплате поставщику (`AddPaymentProof`): ушло — «ушёл поставщику» у листа. --}}
@if ($proof ?? null)<input type="hidden" name="proof" value="{{ old('proof', $proof) }}">@endif
{{-- Доп. запрос поставщику: что отмечено — с письмом (`mail_messages.requests`, «История», чат менеджера). --}}
@if (($extra ?? null) !== null)
    @foreach ($extra as $t)<input type="hidden" name="extra[]" value="{{ $t->id }}">@endforeach
    @if ($extraCity ?? null)<input type="hidden" name="extra_city" value="{{ $extraCity }}">@endif
@endif
@php
    // Имена известных адресов — тегам «Кому» и «Копии» вместо голой почты.
    $names = $parent ? collect([mb_strtolower((string) $parent->from_email) => $parent->from_name])
        ->merge($parent->addresses->mapWithKeys(fn ($a) => [mb_strtolower($a->email) => $a->name]))->filter()->all() : [];
    $ccOpen = trim((string) old('cc', $defaults['cc'] ?? '')) !== '';
    $cancel = $parent && str_starts_with((string) ($frame ?? ''), 'reply') ? ["{$base}/{$thread->id}/reply/{$parent->id}?cancel=1", $frame]
        : ($thread ? ["{$base}/{$thread->id}/window", 'letters-frame'] : null);
@endphp
{{-- Одна плашка, как в Gmail и Apple Mail (28.10.2026, владелец: «как нормальные люди бы этот редактор сделали»):
     шапка строками «От / Кому / Копия / Тема» с подписью слева, поле письма без рамки, вложения чипами, внизу «Отправить»,
     скрепка и «Aa» (панель форматирования). --}}
{{-- В окне писем — без своей плашки, полями прямо в окне (01.12.2026, владелец: «убрать серую подложку, всё на уровень выше»); ответ в ленте ветки — плашкой. --}}
<div @class(['compose min-w-0', 'compose--flat' => ($frame ?? null) === 'letters-frame'])>
    @if ($errors->any() && ! $errors->has('to') && ! $errors->has('cc'))<p class="field-error px-4 pt-3">{{ $errors->first() }}</p>@elseif ($interestRepeat)<p class="field-error px-4 pt-3">{{ $interestRepeat }}</p>@endif
    @if ($refuse ?? null)
        <p class="flex items-center gap-2 px-4 pt-3 text-sm text-ink-muted"><x-ui.icon name="archive" class="size-4 shrink-0"/><span>{{ $refuse['deal'] ? 'Письмо уйдёт, сделка отменится, машина в «Архив»' : 'Письмо уйдёт, машина в «Архив»' }}</span></p>
    @endif
    @if ($plan ?? null)
        <p class="flex items-center gap-2 px-4 pt-3 text-sm text-ink-muted"><x-ui.icon name="wait" class="size-4 shrink-0"/><span>Уйдёт само, когда менеджер нажмёт «Беру в работу»{{ $plan === 'wait' ? '' : '. Менеджера спросим сейчас' }}</span></p>
    @endif
    {{-- «От» — строкой, только когда есть из чего выбрать (04.11.2026, владелец про вид редактора: серая строка с одним ящиком
         занимала место на телефоне); один ящик — скрытым полем. --}}
    @php
        $side = ($base ?? '/work/mail') === '/mail' ? \App\Mail\Scope::Park : \App\Mail\Scope::Offers;
        // Окно писем (фрейм `letters-frame`): «От» — в заголовке окна, а не строкой (01.12.2026, владелец: «заголовок неадекватно
        // много места занимает; „Новое письмо (deal@xcar.ru)“, по клику — выбор, справа кнопка на сделку, как в письмах»).
        $inWindow = ($frame ?? null) === 'letters-frame';
        $titleCar = $side === \App\Mail\Scope::Park ? (($vehicle ?? null) ?? $thread?->vehicle) : ($offer ?? $thread?->offer);
    @endphp
    @if ($inWindow)
        <input type="hidden" name="account" value="{{ old('account', $account->slug) }}">
        <template data-window-title>
            <span class="compose-title">{{ match ($mode ?? 'new') { 'reply' => 'Ответ', 'forward' => 'Пересылка', default => 'Новое письмо' } }}
                @if ($accounts->count() > 1)
                    {{-- Без имени и вне формы (шаблон уезжает в шапку окна): выбор пишет скрытое поле формы и меняет подпись. --}}
                    <span class="compose-title-pick">
                        <span class="compose-title-from">(<span data-compose-from>{{ $accounts->firstWhere('slug', old('account', $account->slug))?->email ?? $account->email }}</span>)</span>
                        <x-ui.icon name="unfold" class="compose-title-chev size-4"/>
                        <select aria-label="От кого"
                                onchange="const f = document.getElementById('compose-{{ $frame }}'); this.parentNode.querySelector('[data-compose-from]').textContent = this.selectedOptions[0].dataset.email; if (f) { f.elements.account.value = this.value; f.querySelectorAll('[data-sign-account]').forEach(s => s.hidden = s.dataset.signAccount !== this.value) }">
                            @foreach ($accounts as $a)
                                <option value="{{ $a->slug }}" data-email="{{ $a->email }}" @selected(old('account', $account->slug) === $a->slug)>{{ $a->email }}@if ($a->scope !== $side), {{ $a->scope === \App\Mail\Scope::Park ? 'парковка' : 'CRM' }}@endif</option>
                            @endforeach
                        </select>
                    </span>
                @else
                    <span class="compose-title-from">({{ $account->email }})</span>
                @endif
            </span>
        </template>
        @if ($titleCar)
            <template data-window-tools>
                @if ($side === \App\Mail\Scope::Park)<x-mail.case-head :vehicle="$titleCar" :base="$base" park compact/>@else<x-mail.case-head :offer="$titleCar" :base="$base" compact/>@endif
            </template>
        @endif
    @elseif ($accounts->count() > 1)
        <div class="compose-row">
            <span class="compose-label">От</span>
            <select name="account" class="compose-from" aria-label="От кого"
                    onchange="this.closest('.compose').querySelectorAll('[data-sign-account]').forEach(s => s.hidden = s.dataset.signAccount !== this.value)">
                @foreach ($accounts as $a)
                    {{-- Ящик другой стороны (у админа: storage@ в CRM, deal@ на парковке) — с её названием: письмо ляжет в её почту. --}}
                    <option value="{{ $a->slug }}" @selected(old('account', $account->slug) === $a->slug)>{{ $a->fromName() }} &lt;{{ $a->email }}&gt;@if ($a->scope !== $side), {{ $a->scope === \App\Mail\Scope::Park ? 'парковка' : 'CRM' }}@endif</option>
                @endforeach
            </select>
        </div>
    @else
        <input type="hidden" name="account" value="{{ $account->slug }}">
    @endif
    <x-mail.recipients name="to" label="Кому" :value="$defaults['to']" :url="$base.'/addresses'" :names="$names" required>
        <button type="button" class="compose-cc-toggle" @if ($ccOpen) hidden @endif
                onclick="const r = this.closest('.compose').querySelector('.compose-recipients[hidden]'); if (r) { r.hidden = false; r.querySelector('.recipients-input').focus(); } this.hidden = true">Копия</button>
    </x-mail.recipients>
    <x-mail.recipients name="cc" label="Копия" :value="$defaults['cc']" :url="$base.'/addresses'" :names="$names" :hidden="! $ccOpen"/>
    <div class="compose-row">
        <label for="compose-subject-{{ $frame ?? 'page' }}" class="compose-label">Тема</label>
        <input id="compose-subject-{{ $frame ?? 'page' }}" name="subject" value="{{ old('subject', $defaults['subject']) }}" class="compose-input" autocomplete="off">
    </div>
    <div class="compose-body">
        @if (($extra ?? null) !== null && ($extraNoProof ?? false))<p class="compose-note">Документа об оплате в системе нет, приложить скрепкой</p>@endif
        {{-- Шаблоны нового письма и готовые ответы парковки (`Template::replies`) — лентой чипов над текстом, а не строкой шапки
             (04.11.2026: подпись «Шаблон» ломала колонку подписей, белые пилюли резались краем). Ответ перечитывается в своём
             фрейме. Без предзагрузки: выбор «Фотоотчёта» собирает акт и кадры, наведение мышью не должно. --}}
        @if ($templates->isNotEmpty() && $mode !== 'forward')
            <div class="compose-templates">
                @foreach ($templates as $t)
                    <a href="{{ request()->fullUrlWithQuery(['template' => $t->id, 'extra' => null, 'picked' => null, 'pick' => null, 'city' => null]) }}" class="compose-template" @if (request()->query('template') == $t->id) aria-current="true" @endif data-turbo-frame="{{ $mode === 'new' ? 'letters-frame' : $frame }}" data-turbo-prefetch="false">{{ $t->name }}</a>
                @endforeach
            </div>
        @endif
        @if (($extra ?? null) !== null)
            {{-- Доп. запрос поставщику — лаймовой кнопкой справа на первой строке текста (01.12.2026, владелец выбрал «З» из восьми
                 мест: «явное „Доп. запрос“ зелёным в поле, где пишется письмо»), выбор — шторкой (`x-mail.extra-pick`). Текст первой
                 строки обтекает кнопку (`.compose-write--extra`). --}}
            <div class="compose-write compose-write--extra">
                <x-mail.extra-pick :picked="$extra" :all="$extraAll" :city="$extraCity ?? null" :want="$extraWant ?? null" :frame="$frame ?? 'letters-frame'"/>
                <x-ui.editor name="body" :value="$defaults['body']" :focus="$parent && ($defaults['quote'] ?? null) === 'reply'" bare/>
            </div>
        @else
            <x-ui.editor name="body" :value="$defaults['body']" :focus="$parent && ($defaults['quote'] ?? null) === 'reply'" bare/>
        @endif
        {{-- Подпись — не в тексте, а под ним, как в почтовых клиентах (30.11.2026, владелец: «по умолчанию включена, галочкой,
             а не дроп-дауном, и видна, пока пишешь»). Дописывает `Composer::create` (`Signoff`); подпись — ящика из «От». --}}
        <div class="compose-sign">
            <input type="hidden" name="signature" value="0">
            <label class="check compose-sign-check"><input type="checkbox" name="signature" value="1" @checked(old('signature', '1') === '1')><span>Подпись</span></label>
            @foreach ($accounts->count() > 1 ? $accounts : collect([$account]) as $a)
                <div class="compose-sign-body" data-sign-account="{{ $a->slug }}" @if ($a->slug !== old('account', $account->slug)) hidden @endif>{!! \App\Mail\Signoff::html($a, auth()->user(), \App\Mail\Signoff::LOGO) !!}</div>
            @endforeach
        </div>
        {{-- Исходное письмо — чипом под текстом (04.11.2026): цитату при отправке приклеивает `Composer::create`, снятая галка —
             ответ без неё. «Из дела» снято (06.11.2026, владелец: «бесполезная херня»): файлы — скрепкой и «Документ из фото». --}}
        @if ($parent && ! empty($defaults['quote']))
            <div class="compose-extras">
                @if ($parent && ! empty($defaults['quote']))
                    <details class="compose-quote" name="compose-extra-{{ $frame ?? 'page' }}">
                        <summary class="compose-chip">
                            <label class="check" onclick="event.stopPropagation()"><input type="checkbox" name="quote" value="{{ $defaults['quote'] }}" @checked(old('quote', $errors->any() ? null : $defaults['quote']) !== null)></label>
                            <span>{{ $defaults['quote'] === 'forward' ? 'Пересылаемое письмо' : 'Исходное письмо' }}</span>
                            <x-ui.chevron class="compose-quote-chev"/>
                        </summary>
                        <div class="compose-quote-body trix-content">{!! app(\App\Mail\Composer::class)->withQuote('', $parent, $defaults['quote']) !!}</div>
                    </details>
                @endif
            </div>
        @endif
        <div id="compose-files" class="compose-files" data-controller="files">
            @if ($parent && !empty($defaults['forward']))
                @foreach ($parent->files() as $file)
                    <label class="compose-file check"><input type="checkbox" name="forward[]" value="{{ $file->id }}" checked><span class="truncate"><x-ui.file-name :name="$file->filename"/></span><span class="text-ink-muted">{{ $file->humanSize() }}</span></label>
                @endforeach
            @endif
            @foreach (old('files', $defaults['files'] ?? []) as $path)
                @include('admin.mail.file-row', ['path' => $path, 'name' => substr(basename($path), 37)])
            @endforeach
        </div>
        <div data-photos-target="failed" class="flex flex-col gap-1 empty:hidden"></div>
        @error('files')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror
        <input type="file" multiple class="sr-only" tabindex="-1" data-photos-target="input" data-action="change->photos#upload">
        <div hidden data-photos-target="progress" class="mt-2">
            <div class="mb-1 text-sm text-ink-muted" data-label></div>
            <div class="h-1.5 overflow-hidden rounded-full bg-surface-3"><div class="h-full bg-accent transition-[width]" data-bar style="width:0"></div></div>
        </div>
    </div>
    {{-- Почтовый сервер не принял письмо — причина словами (`SendError`), текст и вложения на месте (`compose_send_controller`). --}}
    <p class="compose-status" role="alert" data-compose-send-target="error" hidden></p>
    <div class="compose-foot">
        {{-- «Отправить» ждёт настоящей отправки (15.11.2026, владелец: «пока письмо не отправилось, редактор тупо не закрывается,
             анимация — в редакторе при нажатии на „Отправить“»): крутилка «Отправляем», ушло — зелёная с галкой SF «Отправлено». --}}
        <button type="submit" class="btn btn-accent btn-s compose-send" data-compose-send-target="button" @if ($sendWarn !== '') {{ \App\Offers\Warnings::html($sendWarn, ($plan ?? null) ? 'Да, запланировать' : 'Да, отправить') }} @endif>
            <span class="compose-send-mark"><svg class="compose-send-ring" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/></svg>{{-- не значок: кольцо ожидания --}}<x-ui.icon name="recommended" class="compose-send-tick size-full"/></span>
            <span class="compose-send-label" data-compose-send-target="label">{{ ($plan ?? null) ? 'Запланировать' : 'Отправить' }}</span>
        </button>
        <button type="button" class="compose-tool" data-action="photos#pick" aria-label="Приложить файл" title="Приложить файл"><x-ui.icon name="attach" class="size-5"/></button>
        {{-- Документ из фото одним PDF (06.11.2026, Сергей: акт выдачи проще сфоткать) — письма парковки о машине. --}}
        @if (($vehicle ?? null) && $mode !== 'forward')
            <x-ui.photo-pdf :id="'pdf-'.($frame ?? 'page')" :url="$base.'/file/pdf'" split :vehicle="$vehicle->id" append="#compose-files" label="" button="compose-tool"
                :name="($report ?? null) === 'release' ? 'Акт выдачи' : ''" :chips="['Акт выдачи', 'АПП', 'Разрешение на выдачу', 'Доверенность', 'Акт приёма']"/>
        @endif
        <button type="button" class="compose-tool compose-format" aria-label="Форматирование" title="Форматирование"
                onclick="this.closest('.compose').toggleAttribute('data-format'); this.classList.toggle('is-on')">Aa</button>
        {{-- Новое письмо без ветки — «Отмена» закрывает окно (`letters:close`). --}}
        @if ($cancel)<a href="{{ $cancel[0] }}" class="compose-cancel" data-turbo-frame="{{ $cancel[1] }}" data-compose-send-target="cancel">Отмена</a>@else<button type="button" class="compose-cancel" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:close" data-compose-send-target="cancel">Отмена</button>@endif
    </div>
</div>

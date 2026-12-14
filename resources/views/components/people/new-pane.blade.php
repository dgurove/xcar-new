{{-- Панель «+ Новый …» шторки выбора (18.10.2026): данными — имя, фамилия, телефон (покупателю — без него) и свои поля места (у исполнителя город и
     СДЭК, у заказчика — название, контакт, адрес); «Ссылкой» — где человек может прийти сам. Отправляет JSON
     (`people_pick_controller#create`), без формы: шторка стоит и внутри чужих форм. Успех — в той же панели: данные входа
     или ссылка с «Отправить» и «Скопировать». Поля — `_person[…]`: чужая форма их игнорирует. passport — покупателю можно
     сразу приложить паспорт (07.11.2026, владелец: «прикрепить фотки или пдф, чтобы сам имя фамилию распознал, а на
     следующем шаге сканы подставил и заполнил»): тогда имя по желанию, файлы уходят с ним (`StorePassportScan`). --}}
{{-- kinds — покупатель сделки в CRM (30.11.2026, владелец: «жму „Новый покупатель“ — какой паспорт, это юрлицо»): сверху «Физ. лицо |
     ИП | Юр. лицо»; ИП и юрлицо отправляют форму плитки вида (`x-deal.buyer`, id `{kinds}-ip|company`) — черновик с реквизитами. --}}
@props(['kind', 'link' => false, 'uid', 'passport' => false, 'access' => true, 'kinds' => null])
@php
    // Сотрудник и исполнитель вывоза (06.12.2026, владелец): паспорт по желанию и распознаётся, телефон необязателен — без него нет входа.
    $loose = in_array($kind, \App\Http\PeopleController::PASSPORT_KINDS, true);
    $passport = ($kind === 'buyer' && $passport) || $loose;
    $f = fn (string $key) => '_person['.$key.']';
    $id = fn (string $key) => 'pp-'.$uid.'-'.$key;
@endphp
<div class="people-new" data-people-pick-target="newPane" data-mode="person">
    <div data-people-pick-target="form" class="flex flex-col gap-4">
        @if ($link)
            <div class="segment" role="radiogroup">
                <label><input type="radio" name="_pp_mode_{{ $uid }}" value="person" checked data-action="people-pick#mode"><span>Ввести данные</span></label>
                <label><input type="radio" name="_pp_mode_{{ $uid }}" value="link" data-action="people-pick#mode"><span>Ссылкой</span></label>
            </div>
        @endif
        @if ($kind === 'buyer' && $kinds)
            <div class="people-person segment" role="radiogroup">
                <label><input type="radio" name="_pp_kind_{{ $uid }}" checked><span>Физ. лицо</span></label>
                <label><button type="submit" form="{{ $kinds }}-ip" class="absolute inset-0 opacity-0" aria-label="ИП"></button><span>ИП</span></label>
                <label><button type="submit" form="{{ $kinds }}-company" class="absolute inset-0 opacity-0" aria-label="Юр. лицо"></button><span>Юр. лицо</span></label>
            </div>
        @endif
        @if ($passport)
            {{-- Паспорт — первым и отдельно от имени (11.11.2026, владелец: «не доходит, что имя и фамилию необязательно
                 вводить, если прикрепить паспорт»): кнопка, под ней что будет, ниже «или вручную» — имя без звёздочки
                 (сервер требует имя или паспорт). Страницы можно в любом порядке — `ReadPassport` разложит сам. --}}
            <div class="people-person flex flex-col gap-2">
                <label class="btn btn-quiet btn-block cursor-pointer">
                    <x-ui.icon name="attach" class="size-5"/> Прикрепить паспорт
                    <input type="file" class="sr-only" accept="image/*,application/pdf" multiple data-people-pick-target="passport" data-action="change->people-pick#passport">
                </label>
                <div class="people-passport-files" data-people-pick-target="passportFiles" hidden></div>
                <p class="px-1 text-sm text-ink-muted">Разворот с фото и прописка, фото или PDF. Имя и данные паспорта заполнятся сами.</p>
                <div class="mt-1 flex items-center gap-3 text-sm text-ink-muted"><span class="h-px flex-1 bg-line"></span>или вручную<span class="h-px flex-1 bg-line"></span></div>
            </div>
        @endif
        <div class="people-person fields">
            @if ($kind === 'depot')
                <x-ui.field :name="$f('name')" :id="$id('name')" label="Название" required autocomplete="off" placeholder="Например: Киров, Северная" data-people-field="name"/>
                <x-ui.field :name="$f('city')" :id="$id('city')" label="Город" autocomplete="off" data-people-field="city"/>
                <x-ui.field :name="$f('address')" :id="$id('address')" label="Адрес" type="textarea" data-people-field="address"/>
                <x-ui.field :name="$f('contact_name')" :id="$id('contact')" label="Кто на месте" autocomplete="off" data-people-field="contact_name"/>
                <x-ui.field :name="$f('phone')" :id="$id('phone')" label="Телефон" type="tel" data-people-field="phone"/>
            @elseif ($kind === 'client')
                <x-ui.field :name="$f('name')" :id="$id('name')" label="Название" required autocomplete="off" data-people-field="name"/>
                <x-ui.field :name="$f('contact_name')" :id="$id('contact')" label="Контакт" autocomplete="off" data-people-field="contact_name"/>
                <x-ui.field :name="$f('phone')" :id="$id('phone')" label="Телефон" type="tel" data-people-field="phone"/>
                <x-ui.field :name="$f('address')" :id="$id('address')" label="Откуда забирать" type="textarea" data-people-field="address"/>
            @else
                <x-ui.field :name="$f('first_name')" :id="$id('first')" label="Имя" :required="! $passport" autocomplete="off" data-people-field="first_name"/>
                <x-ui.field :name="$f('last_name')" :id="$id('last')" label="Фамилия" autocomplete="off" data-people-field="last_name"/>
                {{-- Покупатель — по имени (05.11.2026, владелец: «не хотят прикладывать данные покупателей, потому что просит
                     телефон — убери; почту тоже не надо»): вход ему дают потом, на его странице. --}}
                @unless ($kind === 'buyer')<x-ui.field :name="$f('person_phone')" :id="$id('phone')" label="Телефон" type="tel" :required="! $loose" data-people-field="person_phone"/>@endunless
                @if ($kind === 'buyer')
                @elseif ($kind === 'contractor')
                    <x-ui.field :name="$f('logistics_city')" :id="$id('city')" label="Город" data-people-field="logistics_city"/>
                    <x-ui.field :name="$f('cdek_point')" :id="$id('cdek')" label="Пункт СДЭК" type="textarea" data-people-field="cdek_point"/>
                @else
                    <x-ui.field :name="$f('person_email')" :id="$id('email')" label="Почта" type="email" data-people-field="person_email"/>
                @endif
            @endif
        </div>
        @if ($kind === 'buyer' && $access)
            {{-- Доступ к предложениям — сразу (11.11.2026, владелец: «показывать ли ему предложения или это чисто паспортные
                 данные»): «Только для сделки» (по умолчанию) — без доступа; «С доступом» — чем войдёт и что видит, пароль —
                 в панели «Готово». Ссылкой человек приходит сам — там доступ и так есть. --}}
            <div class="people-person people-access flex flex-col gap-2">
                <div class="segment" role="radiogroup">
                    <label><input type="radio" name="_pp_access_{{ $uid }}" value="none" checked data-people-field="access"><span>Только для сделки</span></label>
                    <label><input type="radio" name="_pp_access_{{ $uid }}" value="open" data-people-field="access"><span>С доступом</span></label>
                </div>
                <p class="people-access-none px-1 text-sm text-ink-muted">Данные для договора. Войти и видеть предложения не сможет, доступ можно дать потом.</p>
                {{-- Чем войдёт и что видит — одной группой полей, как имя выше: без своих заголовков и подсказок. --}}
                <div class="people-access-open fields">
                    <x-ui.field :name="$f('contact')" :id="$id('contact')" label="Телефон или почта" autocomplete="off" autocapitalize="off" data-people-field="contact"/>
                    <x-ui.field :name="$f('buyer_sees')" :id="$id('sees')" label="Видит" :options="['all' => 'Все предложения', 'picked' => 'Выбранные']" value="all" data-people-field="buyer_sees"/>
                </div>
            </div>
        @endif
        <p class="field-error hidden" data-people-pick-target="error"></p>
        <button type="button" class="btn btn-accent btn-block" data-people-pick-target="submit" data-action="people-pick#create">
            <span class="people-person-label">Добавить</span>@if ($link)<span class="people-link-label">Сделать ссылку</span>@endif
        </button>
    </div>

    {{-- Готово: данные входа или ссылка — тут же, с «Отправить» и «Скопировать». --}}
    <div data-people-pick-target="done" hidden class="flex flex-col items-center gap-4 text-center">
        <span class="people-done-mark"><x-ui.icon name="done" class="size-7"/></span>
        <div><div class="text-lg" data-people-pick-target="doneTitle"></div><div class="mt-1 text-sm text-ink-muted" data-people-pick-target="doneSub"></div></div>
        <div class="list w-full text-left" data-people-pick-target="doneRows"></div>
        <div class="acts acts-hero">
            <button type="button" class="act" data-action="people-pick#share" data-people-pick-target="shareBtn"><span class="btn btn-accent btn-round"><x-ui.icon name="share"/></span>Отправить</button>
            <button type="button" class="act" data-action="people-pick#copy"><span class="btn btn-quiet btn-round" data-people-pick-target="copyBtn"><x-ui.icon name="copy"/></span>Скопировать</button>
        </div>
        <button type="button" class="btn btn-accent btn-block" data-action="people-pick#finish" data-people-pick-target="finish">Готово</button>
    </div>
</div>

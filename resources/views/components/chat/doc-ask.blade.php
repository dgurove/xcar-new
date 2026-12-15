{{-- Окна менеджеру, который шлёт фото или файл в чат идущей сделки (10.12.2026, владелец: менеджер прислал паспорт фотками в чат —
     «это не дело»; тексты — `Offers\Warnings`, дословно владельца). Заголовок — «Вы уверены?», вопрос — текстом. Первое: «Это точно не реквизиты?» — лаймовая «Нет,
     пойду загружу в сделку» (файлы снимаются из поля, открывается сделка, `chat_controller#docAskDeal`) и серая «Уверен, это
     другое». Второе: «Точно-точно?» — лаймовые виды документа (сообщение уходит, файлы ложатся в сделку —
     `Site\ChatController::post` с `as`, `FileToDeal`) и серая «Это другое» (просто в чат). Открывает `chat_controller#send`.
     «Это другое», а на фото паспорт (15.12.2026, `Chats\Actions\SniffPassport`, проверка — с выбора фото): экран «Мы узнали паспорт»
     с одной «Перейти в сделку»; ответа ещё нет — «Смотрим документ…» (фото, по нему бежит полоса скана) не дольше 10 с, не успели
     или не паспорт — в чат. --}}
@props(['href'])
@php use App\Offers\Warnings; @endphp
<dialog class="sheet" data-chat-target="docAsk" data-action="click->chat#docAskBackdrop cancel->chat#docAskCancel">
    <div data-pane="first">
        <h2 class="mb-5 text-lg">{{ Warnings::TITLE }}</h2>
        <p class="-mt-3 mb-5 whitespace-pre-line text-ink-muted">{{ Warnings::CHAT_DOC }}</p>
        <div class="flex flex-col gap-2">
            <a href="{{ $href }}" class="btn btn-accent btn-block" data-action="chat#docAskDeal">Нет, пойду загружу в сделку</a>
            <button type="button" class="btn btn-quiet btn-block" data-action="chat#docAskOther">Уверен, это другое</button>
        </div>
    </div>
    <div data-pane="sure" hidden>
        <h2 class="mb-5 text-lg">{{ Warnings::TITLE }}</h2>
        <p class="-mt-3 mb-5 text-ink-muted">{{ Warnings::CHAT_DOC_SURE }}</p>
        <div class="flex flex-col gap-2">
            @foreach (Warnings::CHAT_DOC_KINDS as $as => $label)
                <button type="button" class="btn btn-accent btn-block" data-action="chat#docAskPick" data-as="{{ $as }}">{{ $label }}</button>
            @endforeach
            <button type="button" class="btn btn-quiet btn-block" data-action="chat#docAskPick" data-as="">Это другое</button>
        </div>
    </div>
    <div data-pane="looking" hidden>
        <h2 class="mb-5 text-lg">{{ Warnings::TITLE }}</h2>
        <div class="doc-look" data-doc-look><x-ui.icon name="document" class="doc-look-icon size-8"/></div>
        <p class="mt-3 text-center text-ink-muted">{{ Warnings::CHAT_DOC_LOOKING }}</p>
    </div>
    <div data-pane="passport" hidden>
        <h2 class="mb-5 text-lg">{{ Warnings::TITLE }}</h2>
        <p class="-mt-3 mb-5 text-ink-muted">{{ Warnings::CHAT_DOC_PASSPORT }}</p>
        <a href="{{ $href }}" class="btn btn-accent btn-block" data-action="chat#docAskDeal">Перейти в сделку</a>
    </div>
</dialog>

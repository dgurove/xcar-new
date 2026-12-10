{{-- Окна менеджеру, который шлёт фото или файл в чат идущей сделки (10.12.2026, владелец: менеджер прислал паспорт фотками в чат —
     «это не дело»; тексты — `Offers\Warnings`, дословно владельца). Заголовок — «Вы уверены?», вопрос — текстом. Первое: «Это точно не реквизиты?» — лаймовая «Нет,
     пойду загружу в сделку» (файлы снимаются из поля, открывается сделка, `chat_controller#docAskDeal`) и серая «Уверен, это
     другое». Второе: «Точно-точно?» — лаймовые виды документа (сообщение уходит, файлы ложатся в сделку —
     `Site\ChatController::post` с `as`, `FileToDeal`) и серая «Это другое» (просто в чат). Открывает `chat_controller#send`. --}}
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
</dialog>

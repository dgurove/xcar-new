{{-- Бар поля чата и меню пузыря — одни на чаты сайта и переписку бота (`chat_controller`): чип ответа или правки,
     превью, скрепка кружком, капсула ввода с круглой «отправить» внутри (серая, пока нечего слать); меню — один popover на ленту (ручной: закрывает касание мимо, а не отпущенный после долгого нажатия палец — `chat#open`).
     draft — ключ черновика, accept — что можно приложить (пусто — любой файл, как в мессенджере, 25.11.2026). --}}
@props(['draft', 'placeholder' => 'Сообщение', 'accept' => '', 'step' => null])
<div class="chat-bar">
    @if ($step)
        {{-- Чип «С кнопками» (10.11.2026): отмечен — сообщение уйдёт менеджеру с кнопками его шага, после отправки снимается. --}}
        <label class="chat-step-chip"><input type="checkbox" class="sr-only chat-step-box" data-chat-target="step" value="{{ $step->id }}"><x-ui.icon name="done" class="chat-step-tick size-4"/>С кнопками: {{ $step->title }}</label>
    @endif
    <div class="chat-state" data-chat-target="state" hidden>
        <x-ui.icon name="reply" class="size-4 shrink-0 text-accent-text" data-chat-target="stateIcon"/>
        <div class="min-w-0 flex-1"><div class="truncate text-xs text-accent-text" data-chat-target="stateName"></div><div class="truncate text-sm" data-chat-target="stateText"></div></div>
        <button type="button" class="btn btn-ghost btn-s px-2" data-action="chat#cancel" aria-label="Отменить"><x-ui.icon name="close" class="size-4"/></button>
    </div>
    <div class="chat-previews" data-chat-target="previews" hidden></div>
    <form method="post" class="chat-form" data-chat-target="form" data-action="submit->chat#send" data-controller="draft" data-draft-key-value="{{ $draft }}">
        <input type="file" @if ($accept) accept="{{ $accept }}" @endif multiple class="sr-only" tabindex="-1" data-chat-target="files" data-action="change->chat#filesPicked">
        {{-- Строка ввода как в Telegram и Сообщениях iOS 26 (16.12.2026, владелец по макету): скрепка — кружком, поле — капсулой,
             «отправить» — лаймовым кружком со стрелкой внутри поля у правого края. --}}
        <button type="button" class="chat-attach" data-action="chat#pick" aria-label="Приложить"><x-ui.icon name="attach" class="size-[22px]"/></button>
        <div class="chat-input"><textarea name="text" rows="1" placeholder="{{ $placeholder }}" data-chat-target="input" data-action="keydown->chat#keydown input->chat#typed change->chat#typed paste->chat#paste" enterkeyhint="enter"></textarea><button class="chat-send is-empty" aria-label="Отправить" data-chat-target="submit"><x-ui.icon name="send-up" class="size-[18px]"/></button></div>
    </form>
</div>
<div class="menu" popover="manual" data-chat-target="menu" role="menu">
    <button type="button" class="menu-item w-full" role="menuitem" data-action="chat#reply"><x-ui.icon name="reply" class="size-5"/>Ответить</button>
    <button type="button" class="menu-item w-full" role="menuitem" data-action="chat#copy" data-chat-target="copyItem"><x-ui.icon name="copy" class="size-5"/>Скопировать</button>
    <button type="button" class="menu-item w-full" role="menuitem" data-action="chat#startEdit" data-chat-target="ownItem editItem"><x-ui.icon name="edit" class="size-5"/>Изменить</button>
    <button type="button" class="menu-item w-full text-danger" role="menuitem" data-action="chat#remove" data-chat-target="removeItem"><x-ui.icon name="delete" class="size-5"/><span>Удалить</span></button>
</div>

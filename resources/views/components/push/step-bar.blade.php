{{-- Строка заголовка шага окна пушей и Telegram (18.12.2026, шторки iOS 26): заголовок слева 20/600 и «×» парящим кружком — как у
     `x-ui.sheet`, только у каждого шага свой заголовок. «×» закрывает так же, как раньше «Не сейчас». target — имя цели заголовка
     у контроллера (`blockedTitle` у пушей, `title` у Telegram), action — что делает «×». --}}
@props(['title', 'target' => null, 'action' => 'push-offer#later', 'controller' => 'push-offer'])
<div class="sheet-bar tg-bar">
    <h2 class="sheet-h" @if ($target) data-{{ $controller }}-target="{{ $target }}" @endif {{ $attributes }}>{{ $title }}</h2>
    <button type="button" class="sheet-close" data-action="{{ $action }}" aria-label="Закрыть"><x-ui.icon name="close" bold class="size-5"/></button>
</div>

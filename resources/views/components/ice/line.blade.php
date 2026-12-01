{{-- Строка «Аккаунт заморожен» под подтверждением подо льдом (01.12.2026, вариант 4 макетов): нажатие — окно `x-ice.dialog`. --}}
<button type="button" {{ $attributes->class('ice-line') }} data-ice-open>
    <span class="ice-line-dot"><x-ice.flake class="size-[18px]"/></span>
    <span class="ice-line-text">Аккаунт заморожен<span>Подтверждать можно после закрытия долгов</span></span>
    <x-ui.icon name="chevron-right" class="size-4 shrink-0 text-ink-dim"/>
</button>

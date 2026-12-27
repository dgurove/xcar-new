{{-- Строка денег в `.list`: кружок способа (тон — состояние), что это и одной строкой когда и как, справа сумма.
     Одна на кабинет, CRM и поступления. `opens` — id шторки: строка кнопкой с «›» (обёртка с `data-controller="sheet"` — у места), `chevron` — «›» у ссылки. `acts` — кнопки под строкой (Поступило, Вернуть), `strike` — не поступило. --}}
@props(['icon', 'title', 'sub' => null, 'amount' => null, 'tone' => null, 'strike' => false, 'href' => null, 'opens' => null, 'chevron' => false])
@php
    $amountClass = match ($tone) { 'urgent' => 'text-urgent', 'danger' => 'text-ink-muted line-through', 'muted' => 'text-ink-muted', default => '' };
    $tag = $href ? 'a' : ($opens ? 'button' : 'div');
@endphp
<{{ $tag }} @if ($href) href="{{ $href }}" @elseif ($opens) type="button" data-action="sheet#open" aria-haspopup="dialog" aria-controls="{{ $opens }}" @endif {{ $attributes->class(['row money-line', 'w-full text-left' => $opens]) }}>
    <x-ui.row-icon :name="$icon" :tone="$tone" size="s"/>
    <span class="min-w-0 flex-1">
        <span class="block {{ $strike ? 'text-ink-muted line-through' : '' }}">{{ $title }}</span>
        @if ($sub !== null && $sub !== '')<span class="row-sub">{{ $sub }}</span>@endif
    </span>
    @if ($amount !== null)<span class="nums shrink-0 {{ $amountClass }}">{{ \App\Support\Money::rub($amount) }}</span>@endif
    @if ($opens || $chevron)<x-ui.chevron/>@endif
    @isset($acts)<div class="money-acts">{{ $acts }}</div>@endisset
</{{ $tag }}>

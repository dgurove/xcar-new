{{-- Тумблер «Вознаграждение в сумме» (04.12.2026, владелец по 235: «815 это ТС + подбор, 85 это вознаграждение»; «то сверху суммы
     сделки назначают, то из разницы с закупом — непонятно»): справа у подписи поля вознаграждения, слово по положению — «в сумме» или
     «сверху». Включён — вознаграждение внутри суммы сделки, выключен — к ней сверху (`Deal::rewardOnTop`). В форму — `reward_in_sum`
     (0 или 1), сервер переводит в `deals.reward_on_top`. `sheet` — шторка формы: после ошибки — как было вписано. --}}
@props(['onTop' => false, 'id', 'sheet' => null])
@php
    $was = ($sheet === null || old('_sheet') === null || old('_sheet') === $sheet) ? old('reward_in_sum') : null;
    $in = $was !== null ? (bool) $was : ! $onTop;
@endphp
<label class="reward-side" for="{{ $id }}">
    <input type="hidden" name="reward_in_sum" value="0">
    <input type="checkbox" switch class="switch switch-s" id="{{ $id }}" name="reward_in_sum" value="1" @checked($in) {{ $attributes }}>
    <span class="reward-side-in">в сумме</span><span class="reward-side-top">сверху</span>
</label>

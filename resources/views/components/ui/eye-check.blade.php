{{-- «Показывать на сайте» — строкой с тумблером iOS под полем (18.12.2026, владелец по капсуле у подписи VIN: «криво, эпл бы
     так не сделали»; до того глазик у подписи поля — кружком, потом капсулой). Ставится в слот `after` поля (`x-ui.field`,
     `x-ui.vin`); label — что показывать («Показывать VIN на сайте»). В форму — то же поле `name` = `value`, снят — не уходит. --}}
@props(['name', 'checked' => false, 'value' => '1', 'label' => 'Показывать на сайте'])
<label {{ $attributes->merge(['class' => 'site-toggle']) }}>
    <span>{{ $label }}</span>
    <input type="checkbox" class="switch" name="{{ $name }}" value="{{ $value }}" @checked(old($name, $checked))>
</label>

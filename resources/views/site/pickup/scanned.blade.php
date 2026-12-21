{{-- QR-код отсканировали обычной камерой: что это и куда ехать. Имя — сокращённо, телефона и почты нет: страницу откроет
     любой, у кого в руках код. Вошедшему сотруднику стоянки сюда не попасть — его сразу ведёт в дело (`PickupController::scanned`). --}}
@php [$status, $tone] = $pass?->status() ?? ['Код не найден', 'danger']; @endphp
<x-pickup.layout :title="$pass ? 'QR-код' : 'Код не найден'" :photo="$pass ? $photo : null" :name="$pass?->vehicle->titleWithYear()">
    @if ($pass)
        <h1 class="pickup-title">QR-код для сотрудника стоянки</h1>
        <div class="list mt-5">
            @php $w = $pass->planned_at ?? $pass->pickup_on; @endphp
            <div class="row justify-between gap-3"><span class="text-ink-muted">{{ $pass->isIntake() ? 'Въезд на стоянку' : 'Получение ТС' }}</span><span>{{ $pass->dayWords() }}</span></div>
            <div class="row justify-between gap-3"><span class="text-ink-muted">{{ $pass->isIntake() ? 'Собственник' : 'Покупатель' }}</span><span>{{ $pass->shortName() }}</span></div>
            @if ($pass->driver_name)<div class="row justify-between gap-3"><span class="text-ink-muted">Водитель</span><span>{{ \App\Park\Pass::shorten($pass->driver_name) }}</span></div>@endif
            @unless ($pass->isIntake() && $pass->isLive())<div class="row"><span class="pass-state--{{ $tone }}">{{ $status }}</span></div>@endunless
        </div>
        @if ($y = $pass->vehicle->destination())<div class="list mt-4"><x-pickup.yard :yard="$y"/></div>@endif
    @else
        <div class="pickup-empty">
            <span class="pickup-empty-icon"><x-ui.icon name="close" class="size-7"/></span>
            <h1 class="pickup-title">Код не найден</h1>
            <p>Нужно проверить ссылку из письма</p>
            <a href="/" class="btn btn-quiet mt-6">На xcar.ru</a>
        </div>
    @endif
</x-pickup.layout>

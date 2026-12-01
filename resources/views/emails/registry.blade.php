{{-- Тело письма бухгалтеру с реестром за день (`Billing\Registry\SendRegistry`): сводка, как в письме ЮKassa, строки во вложении. --}}
@php use App\Billing\Registry\DailyRegistry; $money = fn ($v) => DailyRegistry::money((float) $v); $td = 'padding:6px 12px 6px 0;border-bottom:1px solid #e5e5e5'; @endphp
<p>Реестр платежей и возвратов по ссылкам на оплату ООО «ПРАЙМ» (xcar.ru) за {{ $registry->day->format('d.m.Y') }} во вложении.</p>
<p><b>Платежи</b></p>
<table style="border-collapse:collapse">
    <tr><td style="{{ $td }};color:#777">Способ</td><td style="{{ $td }};color:#777">Платежей</td><td style="{{ $td }};color:#777">Сумма</td><td style="{{ $td }};color:#777">Комиссия</td><td style="{{ $td }};color:#777">Зачислено</td></tr>
    @foreach ($registry->totals() as $method => $t)
        <tr @if ($method === 'Всего') style="font-weight:bold" @endif><td style="{{ $td }}">{{ $method }}</td><td style="{{ $td }}">{{ $t['count'] }}</td><td style="{{ $td }}">{{ $money($t['sum']) }}</td><td style="{{ $td }}">{{ $money($t['fee']) }}</td><td style="{{ $td }}">{{ $money($t['net']) }}</td></tr>
    @endforeach
</table>
<p><b>Возвраты</b></p>
<p>Возвратов {{ $registry->refunds->count() }} на {{ $money($registry->refunds->sum('amount')) }}</p>
<p style="color:#777">Чеки по оплатам по QR Сбера пробивает касса Эвотор, по картам и SberPay их пробивает ЮKassa. Письмо отправлено автоматически.</p>

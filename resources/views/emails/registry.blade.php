{{-- Письмо бухгалтеру с реестром за день (`Billing\Registry\SendRegistry`), общим видом `emails.layout`: в карточке сводка,
     как у ЮKassa (платежи, комиссия, зачислено, по способам, возвраты), строки каждого платежа — в xlsx вложением. --}}
@extends('emails.layout', [
    'logo' => 'cid:'.\App\Mail\Sender::LOGO_CID,
    'eyebrow' => 'Реестр платежей и возвратов ООО «ПРАЙМ»',
    'title' => 'За '.$registry->day->format('d.m.Y'),
    'preheader' => 'Платежей '.$registry->totals()['Всего']['count'].' на '.\App\Billing\Registry\DailyRegistry::money($registry->totals()['Всего']['sum']),
])
@section('card')
    @php
        use App\Billing\Registry\DailyRegistry;
        $money = fn ($v) => DailyRegistry::money((float) $v);
        $totals = $registry->totals();
        $all = $totals['Всего'];
        $methods = array_filter($totals, fn ($k) => $k !== 'Всего', ARRAY_FILTER_USE_KEY);
        $font = "font-family:Onest,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;";
        $rows = [
            ['head', 'Платежи'],
            ['Сумма платежей', $money($all['sum']), true],
            ['Платежей', $all['count']],
            ['Комиссия', $money($all['fee'])],
            ['Зачислено', $money($all['net']), true],
        ];
        if (count($methods) > 1) {
            $rows[] = ['head', 'По способам'];
            foreach ($methods as $method => $t) {
                $rows[] = [$method, $t['count'].' на '.$money($t['sum'])];
            }
        }
        // Возвратов не было — блока нет (пустой блок не рисуется).
        if ($registry->refunds->isNotEmpty()) {
            $rows[] = ['head', 'Возвраты'];
            $rows[] = ['Сумма возвратов', $money($registry->refunds->sum('amount'))];
            $rows[] = ['Возвратов', $registry->refunds->count()];
        }
    @endphp
    @foreach ($rows as $i => $row)
        @if ($row[0] === 'head')
            <tr><td colspan="2" style="padding:{{ $i ? '20px' : '18px' }} 20px 6px 20px;{{ $font }}font-size:13px;line-height:18px;color:#808080;">{{ $row[1] }}</td></tr>
        @else
            @php $line = ($rows[$i - 1][0] ?? 'head') === 'head' ? '' : 'border-top:1px solid #ececec;'; @endphp
            <tr>
                <td style="padding:12px 8px 12px 20px;{{ $line }}{{ $font }}font-size:15px;line-height:20px;color:#808080;">{{ $row[0] }}</td>
                <td align="right" style="padding:12px 20px 12px 8px;{{ $line }}{{ $font }}font-size:15px;line-height:20px;color:#1d1d1b;white-space:nowrap;{{ ! empty($row[2]) ? 'font-weight:600;' : '' }}">{{ $row[1] }}</td>
            </tr>
        @endif
    @endforeach
    <tr><td colspan="2" style="padding:0 0 8px 0;"></td></tr>
@endsection

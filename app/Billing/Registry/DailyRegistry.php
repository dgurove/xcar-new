<?php

namespace App\Billing\Registry;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\SbpLink;
use App\Billing\Bank\Transaction;
use App\Billing\Receipts\Receipt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Реестр платежей и возвратов по ссылкам за день — бухгалтеру, как присылает ЮKassa (02.12.2026, бухгалтер: «каждый день
 * отчёты по платежам и возвратам»; владелец: все оплаты по ссылкам одним реестром — СБП по QR Сбера и карта/SberPay ЮKassa).
 * Платёж — успешная попытка, время — когда заплатили у провайдера (ЮKassa `captured_at`, наклейка — время операции в
 * выписке, «Плати QR» — время операции Сбера). Комиссия: ЮKassa — сколько не дошло (`income_amount`), наклейка — комиссия
 * Сбера из назначения строки выписки. Возвраты — попытки с `refunded_at` за день и чеки возврата кассы по оплатам без попытки
 * (оплату по наклейке привязали руками и отменили).
 */
final class DailyRegistry
{
    public const PAY_HEAD = ['№', 'Время', 'Способ', 'Сумма платежа', 'Надбавка', 'Зачтено в счёт', 'Комиссия', 'Зачислено',
        'Счёт', 'За что', 'Плательщик', 'Почта для чека', 'Чек', 'Ссылка на чек', 'Платёжка банка', 'ID операции'];

    public const REFUND_HEAD = ['№', 'Время', 'Способ', 'Сумма возврата', 'Счёт', 'За что', 'Чек', 'ID операции'];

    /** @var Collection<int, array> */
    public Collection $payments;

    /** @var Collection<int, array> */
    public Collection $refunds;

    public function __construct(public Carbon $day)
    {
        $this->day = $day->copy()->startOfDay();
        $this->payments = $this->payments();
        $this->refunds = $this->refunds();
    }

    public function isEmpty(): bool
    {
        return $this->payments->isEmpty() && $this->refunds->isEmpty();
    }

    /** Итоги по способу и общий: число, сумма, комиссия, зачислено. @return array<string, array{count: int, sum: float, fee: float, net: float}> */
    public function totals(): array
    {
        $sum = fn (Collection $rows) => ['count' => $rows->count(), 'sum' => round($rows->sum('amount'), 2),
            'fee' => round($rows->sum(fn ($r) => (float) $r['fee']), 2), 'net' => round($rows->sum(fn ($r) => (float) $r['net']), 2)];
        $by = $this->payments->groupBy('method')->map($sum)->all();

        return $by + ['Всего' => $sum($this->payments)];
    }

    public function filename(): string
    {
        return 'Реестр платежей '.$this->day->format('d.m.Y').'.xlsx';
    }

    /** Файл: «Платежи» и «Возвраты», шапка листа — что и за какой день, числа числами, внизу итоги. */
    public function xlsx(): string
    {
        $book = new Spreadsheet;
        $pay = $book->getActiveSheet()->setTitle('Платежи');
        $this->sheet($pay, 'Реестр платежей ООО «ПРАЙМ» по ссылкам на оплату за '.$this->day->format('d.m.Y'), self::PAY_HEAD,
            $this->payments->values()->map(fn ($r, $i) => [$i + 1, $r['at'], $r['method'], $r['amount'], $r['surcharge'], $r['applied'],
                $r['fee'], $r['net'], $r['invoice'], $r['title'], $r['payer'], $r['email'], $r['receipt'], $r['receipt_url'], $r['bank_doc'], $r['id']])->all(),
            money: ['D', 'E', 'F', 'G', 'H']);
        $row = $pay->getHighestRow() + 2;
        foreach ($this->totals() as $method => $t) {
            $pay->setCellValue('A'.$row, $method.': платежей '.$t['count'].', на '.self::money($t['sum']).', комиссия '.self::money($t['fee']).', зачислено '.self::money($t['net']));
            $pay->getStyle('A'.$row)->getFont()->setBold($method === 'Всего');
            $row++;
        }
        $back = $book->createSheet()->setTitle('Возвраты');
        $this->sheet($back, 'Реестр возвратов ООО «ПРАЙМ» по ссылкам на оплату за '.$this->day->format('d.m.Y'), self::REFUND_HEAD,
            $this->refunds->values()->map(fn ($r, $i) => [$i + 1, $r['at'], $r['method'], $r['amount'], $r['invoice'], $r['title'], $r['receipt'], $r['id']])->all(),
            money: ['D']);
        $back->setCellValue('A'.($back->getHighestRow() + 2), 'Возвратов '.$this->refunds->count().' на '.self::money(round($this->refunds->sum('amount'), 2)));
        $book->setActiveSheetIndex(0);
        $out = fopen('php://memory', 'r+');
        (new Xlsx($book))->save($out);
        $book->disconnectWorksheets();
        rewind($out);

        return (string) stream_get_contents($out);
    }

    public static function money(float $v): string
    {
        return number_format($v, 2, ',', ' ').' ₽';
    }

    /** @param list<list<mixed>> $rows */
    private function sheet(Worksheet $sheet, string $title, array $head, array $rows, array $money): void
    {
        $sheet->setCellValue('A1', $title)->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $sheet->fromArray($head, null, 'A3');
        $last = Coordinate::stringFromColumnIndex(count($head));
        $sheet->getStyle('A3:'.$last.'3')->getFont()->setBold(true);
        if ($rows) {
            $sheet->fromArray($rows, null, 'A4', true);
            $end = 3 + count($rows);
            foreach ($money as $col) {
                $sheet->getStyle($col.'4:'.$col.$end)->getNumberFormat()->setFormatCode('#,##0.00');
            }
            $sheet->getStyle('B4:B'.$end)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DATETIME);
        }
        foreach (range(1, count($head)) as $i) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
        $sheet->freezePane('A4');
    }

    /** @return Collection<int, array> */
    private function payments(): Collection
    {
        return AcquiringPayment::where('status', 'succeeded')
            ->whereBetween('created_at', [$this->day->copy()->subDays(5), $this->day->copy()->endOfDay()])
            ->with(['link.invoice.party', 'payment', 'payout'])->orderBy('id')->get()
            ->map(fn (AcquiringPayment $a) => $this->paymentRow($a))
            ->filter(fn (array $r) => $r['time']->isSameDay($this->day))
            ->sortBy(fn (array $r) => $r['time']->getTimestamp())->values();
    }

    private function paymentRow(AcquiringPayment $a): array
    {
        $tx = $a->payout;
        $sticker = $a->provider === 'sbp_link';
        $time = self::paidAt($a);
        $net = $sticker && $tx ? (float) $tx->amount : $a->income_amount;
        $fee = $sticker && $tx ? round(SbpLink::gross($tx) - (float) $tx->amount, 2) : ($net !== null ? round($a->amount - $net, 2) : null);
        $receipt = $this->receipt($a);
        $invoice = $a->link?->invoice;

        return [
            'time' => $time, 'at' => \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($time->copy()), 'method' => self::method($a),
            'amount' => $a->amount, 'surcharge' => $a->surcharge ?: null, 'applied' => $a->applied ?: null, 'fee' => $fee, 'net' => $net,
            'invoice' => $invoice ? ($invoice->isDocument() ? $invoice->label().' от '.$invoice->issued_at->format('d.m.Y') : 'Оплата подбора') : null,
            'title' => $invoice?->receiptTitle(), 'payer' => self::payer($a), 'email' => $a->link?->receiptEmail(),
            'receipt' => $receipt[0], 'receipt_url' => $receipt[1],
            'bank_doc' => $tx ? '№ '.$tx->doc_number.' от '.$tx->booked_at->format('d.m.Y') : null, 'id' => $a->external_id,
        ];
    }

    /** @return Collection<int, array> */
    private function refunds(): Collection
    {
        $range = [$this->day->copy(), $this->day->copy()->endOfDay()];
        $attempts = AcquiringPayment::whereBetween('refunded_at', $range)->with('link.invoice')->orderBy('refunded_at')->get()
            ->map(fn (AcquiringPayment $a) => [
                'time' => $a->refunded_at, 'at' => \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($a->refunded_at->copy()), 'method' => self::method($a),
                'amount' => $a->refunded, 'invoice' => $a->link?->invoice?->label(), 'title' => $a->link?->invoice?->receiptTitle(),
                'receipt' => $this->refundReceipt(Receipt::where('attempt_id', $a->id)), 'id' => $a->refund_id ?: $a->external_id,
            ]);
        // Оплата по наклейке, привязанная руками и потом отменённая: попытки нет, возврат — чек кассы.
        $voided = Receipt::where('operation', Receipt::REFUND)->whereNull('attempt_id')->whereBetween('created_at', $range)->with('payment.invoice')->get()
            ->map(fn (Receipt $r) => [
                'time' => $r->created_at, 'at' => \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($r->created_at->copy()), 'method' => 'СБП по QR Сбера',
                'amount' => $r->amount, 'invoice' => $r->payment?->invoice?->label(), 'title' => $r->payment?->invoice?->receiptTitle(),
                'receipt' => $this->refundReceipt(Receipt::whereKey($r->id)), 'id' => $r->external_id,
            ]);

        return $attempts->concat($voided)->sortBy(fn ($r) => $r['time']->getTimestamp())->values();
    }

    /** Когда заплатили у провайдера; не нашли — когда записали оплату. */
    public static function paidAt(AcquiringPayment $a): Carbon
    {
        $at = match ($a->provider) {
            'sbp_link' => $a->payout ? SbpLink::paidAt($a->payout) : null,
            'sber_ecom' => \App\Billing\Acquiring\SberEcom::paidAt((array) $a->payload),
            'sber_qr' => collect(data_get($a->payload, 'order_operation_params', []))->firstWhere('operation_type', 'PAY')['operation_date_time'] ?? null,
            default => data_get($a->payload, 'captured_at') ?? data_get($a->payload, 'created_at'),
        };

        return ($at instanceof Carbon ? $at : ($at ? Carbon::parse($at) : $a->created_at))->copy()->setTimezone(config('app.timezone'));
    }

    /** Кто платил: имя со ссылки, иначе менеджер ссылки или счёта, иначе контрагент счёта (слова «покупатель» в реестре нет). */
    private static function payer(AcquiringPayment $a): ?string
    {
        $link = $a->link;
        $named = $link && $link->payer_kind !== \App\Billing\Acquiring\PayerKind::Self ? ($link->payer_name ?: $link->payerUser?->name) : $link?->creator?->name;

        return $named ?: $link?->invoice?->manager()?->name ?: $link?->invoice?->party?->name;
    }

    private static function method(AcquiringPayment $a): string
    {
        return match (true) {
            $a->provider === 'sbp_link' => 'СБП по QR Сбера',
            $a->provider === 'sber_ecom' => match ($a->method) {
                'bank_card' => 'Карта (шлюз Сбера)',
                'sberbank' => 'SberPay (шлюз Сбера)',
                default => $a->via === 'card' ? 'Карта или SberPay (шлюз Сбера)' : 'СБП через шлюз Сбера',
            },
            $a->provider === 'sber_qr' => 'СБП (Плати QR Сбера)',
            $a->method === 'bank_card' => 'Карта (ЮKassa)',
            $a->method === 'sberbank' => 'SberPay (ЮKassa)',
            $a->method === 'sbp' => 'СБП (ЮKassa)',
            default => 'ЮKassa',
        };
    }

    /** Чек прихода: кассой Эвотор — ФД и ссылка ОФД, ЮKassa — её «Чеки от ЮKassa». @return array{0: ?string, 1: ?string} */
    private function receipt(AcquiringPayment $a): array
    {
        if ($a->provider === 'yookassa') {
            return [$a->receipt_status === 'succeeded' ? 'Чеки от ЮKassa' : ($a->receipt_status ? 'Чеки от ЮKassa: '.$a->receipt_status : null), null];
        }
        $r = Receipt::where('operation', Receipt::SELL)
            ->where(fn ($q) => $q->where('attempt_id', $a->id)->when($a->payment_id, fn ($q) => $q->orWhere('payment_id', $a->payment_id)))->first();

        return $r ? [self::receiptWord($r), data_get($r->payload, 'ofd_receipt_url')] : ['не пробит', null];
    }

    private function refundReceipt($query): ?string
    {
        $r = (clone $query)->where('operation', Receipt::REFUND)->latest('id')->first();

        return $r ? self::receiptWord($r) : null;
    }

    private static function receiptWord(Receipt $r): string
    {
        return match ($r->status) {
            'done' => 'Эвотор, ФД № '.data_get($r->payload, 'fiscal_document_number'),
            'fail' => 'Эвотор: ошибка, '.$r->error,
            default => 'Эвотор: в обработке',
        };
    }
}

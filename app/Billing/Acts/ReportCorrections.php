<?php

namespace App\Billing\Acts;

use App\Billing\Accrual;
use App\Billing\Closing;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Cars\Car;
use App\Cars\Names;
use App\Mail\Attachment;
use App\Mail\Direction;
use App\Mail\Message;
use App\Park\IntakeActs;
use App\Park\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Правки страховой к отчёт-акту месяца (04.12.2026, владелец: «автоматически предлагать исправления по письму, только они часто
 * обмануть пытаются — не автоматика, а предложение, удобное и красивое»; макет — шторка с разделами). Страховая отвечает в
 * ветке документа (`mail_threads.closing_key`) нашим же xlsx со своими правками и пишет в тексте, кого добавить. Здесь — что
 * отличается от нашего документа, строками:
 * - `field` — VIN, полис, госномер, марка (у нас пусто или другое); денег не меняет, отмечено сразу;
 * - `dates` — приём или выдача; сумма — их столбец против нашей, наш акт рядом; меньше денег — не отмечено и красным;
 * - `add` — ТС из текста письма или их строк, которой в нашем документе нет: у нас «на стоянке» — выдать их датой
 *   (`ReleasePast`), выдана другим днём — поправить день; сумма — наше хранение по их дню;
 * - `remove` — наша строка, которую они убрали («удалено» или её нет): только если в письме есть их день выдачи, иначе решают в
 *   карточке ТС.
 * Применяет `Actions\ApplyReportCorrections`; несогласие — ответом в ветку.
 */
final class ReportCorrections
{
    /** Столбцы отчёт-акта по словам шапки (`ReportSheet`). */
    private const HEAD = ['vin' => 'vin', 'acc' => 'принятия', 'rel' => 'передачи', 'ref' => 'убытк', 'policy' => 'полис', 'plate' => 'регистрац', 'brand' => 'марка', 'sum' => 'стоимост'];

    /** @param list<array<string, mixed>> $items */
    private function __construct(public readonly Message $message, public readonly Carbon $month, public readonly string $group, public readonly array $items) {}

    /** Письмо страховой с xlsx в ветке документа месяца — есть что разбирать (без чтения файла: кнопка у письма). */
    public static function offered(Message $message): bool
    {
        return $message->direction === Direction::In && $message->thread?->closing_key
            && $message->files()->contains(fn (Attachment $a) => str_ends_with(mb_strtolower($a->filename), '.xlsx'));
    }

    public static function for(Message $message): ?self
    {
        if (! self::offered($message) || ! preg_match('/^(\d{4}-\d{2})\|(.+)$/u', (string) $message->thread->closing_key, $m)) {
            return null;
        }
        $month = Carbon::createFromFormat('!Y-m', $m[1])->startOfMonth();
        $theirs = null;
        foreach ($message->files() as $file) {
            if (str_ends_with(mb_strtolower($file->filename), '.xlsx') && ($rows = self::sheet($file)) !== null) {
                $theirs = $rows;
                break;
            }
        }
        if ($theirs === null) {
            return null;
        }

        return new self($message, $month, $m[2], self::diff($month, $m[2], $theirs, self::letterAdds((string) $message->text_body)));
    }

    /** @return Collection<string, Collection<int, array<string, mixed>>> по разделам: free, money, add */
    public function sections(): Collection
    {
        $items = collect($this->items);

        return collect([
            'free' => $items->where('kind', 'field')->values(),
            'money' => $items->whereIn('kind', ['dates', 'remove'])->values(),
            'add' => $items->where('kind', 'add')->values(),
        ]);
    }

    /** Строки нашего документа: ТС → сумма (живой — черновик, отправленный — счёт). @return Collection<int, array{vehicle: Vehicle, amount: float}> */
    public static function ours(Carbon $month, string $group): Collection
    {
        $doc = Closing::draft($month, $group)
            ?? Invoice::ofPark()->where('direction', 'issued')->where('state', '!=', InvoiceState::Void)->whereDate('month', $month->toDateString())->with('charges.vehicle')->get()
                ->first(fn (Invoice $i) => Closing::groupOfInvoice($i) === $group);
        if (! $doc) {
            return collect();
        }

        return $doc->charges->filter(fn ($c) => $c->vehicle)->groupBy('vehicle_id')
            ->map(fn ($g) => ['vehicle' => $g->first()->vehicle, 'amount' => round((float) $g->sum('amount'), 2)])->values();
    }

    /**
     * Строки их файла по шапке: VIN, даты, убыток, полис, госномер, марка, сумма; «удалено» — `gone`. Не наш отчёт-акт — null.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function sheet(Attachment $file): ?array
    {
        $bytes = $file->contents();
        if (! $bytes) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'act').'.xlsx';
        file_put_contents($path, $bytes);
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $rows = $reader->load($path)->getActiveSheet()->toArray(null, false, false, false);
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($path);
        }
        $cols = null;
        $out = [];
        foreach ($rows as $row) {
            if ($cols === null) {
                $found = [];
                foreach ($row as $i => $cell) {
                    $text = mb_strtolower((string) $cell);
                    foreach (self::HEAD as $key => $word) {
                        if (! isset($found[$key]) && str_contains($text, $word)) {
                            $found[$key] = $i;
                        }
                    }
                }
                if (isset($found['vin'], $found['ref'])) {
                    $cols = $found;
                }

                continue;
            }
            $no = trim((string) ($row[0] ?? ''));
            if (str_starts_with(mb_strtolower($no), 'итого')) {
                break;
            }
            if (! ctype_digit($no)) {
                continue;
            }
            $get = fn (string $k) => isset($cols[$k]) ? trim((string) ($row[$cols[$k]] ?? '')) : '';
            $gone = mb_strtolower($get('vin')) === 'удалено' || ($get('ref') === '' && str_contains(mb_strtolower(implode(' ', $row)), 'удал'));
            $out[] = ['no' => (int) $no, 'gone' => $gone, 'vin' => $gone ? '' : $get('vin'), 'acc' => self::day($row[$cols['acc'] ?? -1] ?? null),
                'rel' => self::day($row[$cols['rel'] ?? -1] ?? null), 'ref' => $get('ref'), 'policy' => $get('policy'), 'plate' => $get('plate'),
                'brand' => $get('brand'), 'sum' => self::money($row[$cols['sum'] ?? -1] ?? null)];
        }

        return $cols === null ? null : $out;
    }

    /**
     * «Нужно добавить ТС: 7892/046/05270/26 эволют а969во778 01.08.2026 29.10.2026» — убыток и две даты в строке текста письма.
     *
     * @return list<array{ref: string, acc: ?string, rel: ?string}>
     */
    public static function letterAdds(string $text): array
    {
        // Свой текст без цитаты; ячейки таблицы письма приходят строками — пробелы в один.
        $text = (string) preg_replace('/\s+/u', ' ', preg_split('/\R(?:From|От кого|-----Original)/u', $text)[0]);
        preg_match_all('~([0-9A-ZА-Я]{3,5}/\d{3}/\d{5}/\d{2})\s+(?:\S+\s+){0,6}?(\d{2}\.\d{2}\.\d{4})\s+(\d{2}\.\d{2}\.\d{4})~u', $text, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => ['ref' => $x[1], 'acc' => self::day($x[2]), 'rel' => self::day($x[3])], $m);
    }

    /** @return list<array<string, mixed>> */
    private static function diff(Carbon $month, string $group, array $theirs, array $adds): array
    {
        $ours = self::ours($month, $group);
        $byRef = $ours->keyBy(fn ($o) => self::key((string) $o['vehicle']->ref));
        $byVin = $ours->filter(fn ($o) => $o['vehicle']->vin)->keyBy(fn ($o) => self::key((string) $o['vehicle']->vin));
        $acts = IntakeActs::for($ours->pluck('vehicle'));
        $items = [];
        $seen = [];
        $item = function (array $x) use (&$items) {
            $x['id'] = substr(md5(json_encode([$x['kind'], $x['vehicle']->id, $x['field'] ?? null, $x['theirs'] ?? null])), 0, 12);
            $items[] = $x;
        };

        foreach ($theirs as $row) {
            if ($row['gone']) {
                continue;
            }
            $o = $byRef[self::key($row['ref'])] ?? ($row['vin'] !== '' ? ($byVin[self::key($row['vin'])] ?? null) : null);
            if (! $o) {
                $adds[] = ['ref' => $row['ref'], 'acc' => $row['acc'], 'rel' => $row['rel']];

                continue;
            }
            $v = $o['vehicle'];
            $seen[$v->id] = true;
            foreach (['vin' => 'VIN', 'policy' => 'Полис', 'plate' => 'Госномер'] as $f => $label) {
                $now = (string) $v->{$f === 'policy' ? 'policy_no' : $f};
                if ($row[$f] !== '' && self::key($row[$f]) !== self::key($now)) {
                    $item(['kind' => 'field', 'vehicle' => $v, 'field' => $f, 'label' => $label, 'ours' => $now, 'theirs' => $row[$f], 'delta' => 0, 'on' => true]);
                }
            }
            $brand = $row['brand'] !== '' && self::key($row['brand']) !== self::key((string) $v->plate) ? Names::find($row['brand']) : null;
            if ($brand && $brand['brand'] && $brand['brand']->id !== $v->carRecord()->brand_id && self::key($brand['brand']->name) !== self::key((string) $v->carRecord()->brand?->name)) {
                $item(['kind' => 'field', 'vehicle' => $v, 'field' => 'brand', 'label' => 'Марка', 'ours' => $v->carRecord()->title(), 'theirs' => $brand['brand']->name,
                    'brand_id' => $brand['brand']->id, 'delta' => 0, 'on' => true]);
            }
            $acc = $v->accepted_at?->format('d.m.Y');
            $rel = $v->released_at?->format('d.m.Y');
            if (($row['acc'] && $row['acc'] !== $acc) || ($row['rel'] && $row['rel'] !== $rel)) {
                $delta = $row['sum'] !== null ? round($row['sum'] - $o['amount'], 2) : 0.0;
                $which = $row['acc'] && $row['acc'] !== $acc ? 'intake' : 'release';
                $item(['kind' => 'dates', 'vehicle' => $v, 'field' => $which, 'label' => $which === 'intake' ? 'Приём' : 'Выдача',
                    'ours' => $which === 'intake' ? $acc : $rel, 'theirs' => $which === 'intake' ? $row['acc'] : $row['rel'],
                    'acc' => $row['acc'], 'rel' => $row['rel'], 'delta' => $delta, 'on' => $delta >= 0, 'proof' => $acts[$v->id][$which][0] ?? null]);
            }
        }
        // Наши строки, которых у них нет: убрали.
        foreach ($ours as $o) {
            if (! isset($seen[$o['vehicle']->id]) && ! collect($adds)->contains(fn ($a) => self::key($a['ref']) === self::key((string) $o['vehicle']->ref))) {
                $item(['kind' => 'remove', 'vehicle' => $o['vehicle'], 'label' => 'Убрать', 'ours' => null, 'theirs' => null, 'delta' => -$o['amount'], 'on' => false,
                    'proof' => $acts[$o['vehicle']->id]['release'][0] ?? null]);
            }
        }
        // Добавить: ищем у себя по убытку; уже в документе — пропуск.
        foreach ($adds as $a) {
            $v = Vehicle::withoutGlobalScopes()->whereIn('car_id', Car::where('claim_ref', $a['ref'])->select('id'))->latest('id')->first();
            if (! $v || isset($seen[$v->id]) || $byRef->has(self::key($a['ref'])) || ! $a['rel']) {
                continue;
            }
            $rel = Carbon::createFromFormat('d.m.Y', $a['rel'])->setTime(12, 0);
            $copy = clone $v;
            $copy->released_at = $rel;
            $amount = round((float) Accrual::storage($copy, $rel, fromStart: true)->sum(fn ($s) => is_array($s) ? $s['amount'] : $s->amount), 2);
            $item(['kind' => 'add', 'vehicle' => $v, 'label' => $v->released_at ? 'Выдача' : 'Выдать', 'ours' => $v->released_at?->format('d.m.Y'),
                'theirs' => $a['rel'], 'acc' => $a['acc'], 'rel' => $a['rel'], 'stored' => ! $v->released_at, 'delta' => $amount, 'on' => true]);
        }

        return $items;
    }

    /** Сравнение номеров: заглавные, кириллица как латиница, только буквы и цифры. */
    public static function key(string $s): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtr(mb_strtoupper(trim($s)), ['А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'У' => 'Y', 'Х' => 'X']));
    }

    private static function day(mixed $v): ?string
    {
        if (is_numeric($v) && $v > 30000) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $v))->format('d.m.Y');
        }
        $s = trim((string) $v);

        return preg_match('/^(\d{2})\.(\d{2})\.(\d{4})/', $s, $m) ? "$m[1].$m[2].$m[3]" : null;
    }

    private static function money(mixed $v): ?float
    {
        if (is_numeric($v)) {
            return (float) $v;
        }
        $s = str_replace([' ', "\u{a0}", ','], ['', '', '.'], trim((string) $v));

        return is_numeric($s) ? (float) $s : null;
    }
}

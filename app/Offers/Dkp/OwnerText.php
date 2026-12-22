<?php

namespace App\Offers\Dkp;

use App\Billing\Party;
use App\Offers\DkpDocument;

/**
 * ДКП собственника и акт — прямая сделка (Т-Страхование), физлицо физлицу. Текст — юриста, 11.12.2026 (`resources/docs/dkp/owner.json`:
 * по 20 сканам договоров Т-Страхования), он же был пустым бланком. С 18.12.2026 (владелец: «покупатель по желанию», данные — в линии
 * «____») в линии встаёт то, что знаем: продавец (собственник, если его данные внесены), покупатель (если внесён), машина, город
 * договора, ФИО в акте и расшифровки подписей. Дата, цена, состояние, пробег, ключи — всегда линией под ручку: их вписывают при
 * подписании. Ничего не знаем — выходит тот же бланк.
 */
final class OwnerText
{
    public function __construct(private DkpDocument $doc) {}

    public function build(): Docx
    {
        $d = new Docx;
        $W = Docx::WIDTH;
        $act = false;
        $blocks = json_decode((string) file_get_contents(resource_path('docs/dkp/owner.json')), true)['blocks'];
        foreach ($blocks as $b) {
            match (true) {
                ! empty($b['section']) => (function () use ($d, &$act) {
                    $d->section();
                    $act = true;
                })(),
                isset($b['appendix']) => $d->right($b['appendix']),
                isset($b['name']) => $this->name($d, $b['name']),
                isset($b['title']) => (function () use ($d, $b) {
                    $d->title($b['title'], $b['sub']);
                    // Город — только вписанный в договор: где подпишут, знают при подписании.
                    $d->head($this->doc->contract->city, Docx::runs($b['date']));
                })(),
                isset($b['party']) => $this->party($d, $b['party']),
                isset($b['sec']) => $d->sec($b['sec']),
                isset($b['car']) => $d->car(array_map(fn ($label) => [$label, $this->car($label)], $b['car'])),
                isset($b['lines']) => (function () use ($d, $b, $W) {
                    for ($i = 0; $i < $b['lines']; $i++) {
                        $d->fields([['to' => $W]], ['before' => 240, 'keep' => $i < $b['lines'] - 1]);
                    }
                })(),
                isset($b['fields']) => (function () use ($d, $b, $act) {
                    // Поле акта («Марка, модель», «VIN», «Госномер») — что знаем; цена, пробег, «Другое» — линией.
                    $parts = $b['fields'];
                    if ($act && count($parts) === 2 && is_string($parts[0])) {
                        $parts[1]['v'] = $this->actField($parts[0]);
                    }
                    $d->fields($parts, ['indent' => ! empty($b['indent']), 'before' => $b['before'] ?? 60, 'keep' => ! empty($b['hints']) || ! empty($b['keep'])]);
                    if (! empty($b['hints'])) {
                        $d->hints($b['hints'], false);
                    }
                })(),
                isset($b['signs']) => $this->signs($d, $b['signs']),
                isset($b['p']) => $d->p(Docx::runs($b['p']), ['keep' => ! empty($b['keep']), 'before' => $b['before'] ?? 0, 'after' => $b['after'] ?? 0]),
                default => null,
            };
        }

        return $d;
    }

    private function partyOf(string $role): ?Party
    {
        return $role === 'Продавец' ? $this->doc->seller : $this->doc->buyer;
    }

    /** Сторона договора: ФИО, дата рождения и паспорт, кем выдан и код, адрес регистрации (у организации — юридический). */
    private function party(Docx $d, string $role): void
    {
        $p = $this->partyOf($role);
        $pp = $this->doc->passport($p);
        $person = ! $this->doc->isCompany($p);
        $W = Docx::WIDTH;
        // Обе даты — линии одной длины; серия на 4 цифры — 16 мм, номер на 6 — 23 мм (как в бланке).
        $date = ($W - Docx::textMm('дата рождения ') - Docx::textMm(' паспорт серия ') - Docx::textMm(' № ') - Docx::textMm(' дата выдачи ') - 16 - 23) / 2;
        $birth = Docx::textMm('дата рождения ') + $date;
        $series = $birth + Docx::textMm(' паспорт серия ') + 16;
        $number = $series + Docx::textMm(' № ') + 23;
        $v = fn (string $k) => $person ? $pp[$k] : null;

        $d->fields(['**'.$role.'** ', ['to' => $W, 'v' => $p?->name]], ['before' => 200]);
        $d->hints([['t' => 'фамилия, имя, отчество полностью', 'at' => (Docx::textMm($role.' ', true) + $W) / 2, 'v' => $p?->name]]);
        $d->fields(['дата рождения ', ['to' => $birth, 'v' => $v('birth')], ' паспорт серия ', ['to' => $series, 'v' => $v('series')],
            ' № ', ['to' => $number, 'v' => $v('number')], ' дата выдачи ', ['to' => $W, 'v' => $v('issued_at')]]);
        $d->fields(['выдан ', ['to' => 128, 'v' => $v('issued_by')], ' код подразделения ', ['to' => $W, 'v' => $v('code')]]);
        $d->hints([['t' => 'кем выдан', 'at' => (Docx::textMm('выдан ') + 128) / 2, 'v' => $v('issued_by')]]);
        $d->fields(['адрес регистрации ', ['to' => $W, 'v' => $person ? $pp['address'] : $p?->legal_address]], ['keep' => false]);
    }

    /** Сторона акта — только ФИО: паспорт и адрес уже в договоре. */
    private function name(Docx $d, string $role): void
    {
        $d->fields(['**'.$role.'** ', ['to' => Docx::WIDTH, 'v' => $this->partyOf($role)?->name]], ['before' => 200]);
        $d->hints([['t' => 'фамилия, имя, отчество полностью', 'at' => (Docx::textMm($role.' ', true) + Docx::WIDTH) / 2, 'v' => $this->partyOf($role)?->name]], false);
    }

    /**
     * Подписи: линия подписи и расшифровка между косыми чертами, под ними «подпись» и «фамилия, инициалы». У обеих сторон линии
     * одной длины: блок покупателя — копия блока продавца, сдвинутая к правому полю; расшифровка — «Кузнецов А.В.», если сторона внесена.
     */
    private function signs(Docx $d, array $roles): void
    {
        $sign = 33;
        $name = 47;
        $mid = Docx::textMm(' / ');
        $at = count($roles) > 1 ? [0, 177 - $sign - $mid - $name] : [0];
        $d->fields(array_merge(...array_map(fn ($x, $i) => [...($x ? [['col' => $x]] : []), '**'.$roles[$i].'**'], $at, array_keys($at))), ['before' => 160]);
        $d->fields(array_merge(...array_map(fn ($x, $i) => [...($x ? [['col' => $x]] : []), ['to' => $x + $sign], ' / ',
            ['to' => $x + $sign + $mid + $name, 'v' => $this->doc->signShort($this->partyOf($roles[$i]))], ' /'], $at, array_keys($at))), ['before' => 300]);
        $d->hints(array_merge(...array_map(fn ($x, $i) => [['t' => 'подпись', 'at' => $x + $sign / 2],
            ['t' => 'фамилия, инициалы', 'at' => $x + $sign + $mid + $name / 2, 'v' => $this->doc->signShort($this->partyOf($roles[$i]))]], $at, array_keys($at))), false);
    }

    /** Таблица ТС: значения по подписи строки бланка, не знаем — клетка пустая. */
    private function car(string $label): ?string
    {
        $car = $this->doc->car;
        $offer = $this->doc->offer;

        return match ($label) {
            'Марка, модель' => $this->doc->carName(),
            'Идентификационный номер (VIN)' => $offer->vin,
            'Наименование (тип ТС)' => $this->doc->type(),
            'Год выпуска' => $offer->year ? (string) $offer->year : null,
            'Шасси (рама) №' => $car?->chassis_no ?: null,
            'Кузов (кабина, прицеп) №' => $car?->body_no ?: null,
            'Цвет' => $this->doc->color(),
            'Государственный регистрационный знак' => $car?->plate ?: null,
            'Паспорт ТС (ПТС или ЭПТС), номер и дата выдачи' => $this->doc->ptsLine(),
            'Свидетельство о регистрации ТС, серия, номер и дата выдачи' => filled($car?->sts) ? 'СТС '.trim((string) $car->sts) : null,
            default => null,
        };
    }

    private function actField(string $label): ?string
    {
        return match (trim($label)) {
            'Марка, модель' => $this->doc->carName(),
            'Идентификационный номер (VIN)' => $this->doc->offer->vin,
            'Государственный регистрационный знак' => $this->doc->car?->plate ?: null,
            default => null,
        };
    }
}

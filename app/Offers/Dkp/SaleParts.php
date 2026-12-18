<?php

namespace App\Offers\Dkp;

use App\Billing\Party;
use App\Billing\PartyKind;
use App\Offers\DkpDocument;

/**
 * Общее у ДКП от нашего юрлица (`PrimeText`, `RosText`): шапка «г. … — дата», покупатель в преамбуле, таблица ТС, ключи в акте.
 * Значения — в линии «____» по центру (`Docx::inline`), наши постоянные данные (название, ОГРН, реквизиты) — обычным текстом.
 */
trait SaleParts
{
    public function __construct(private DkpDocument $doc) {}

    /** Текст из данных — без разметки `runs`, только неразрывные пробелы. */
    private static function t(?string $s): string
    {
        return Docx::run(Docx::nb((string) $s));
    }

    /** «Договор № ____» полужирным (номер — `[значение, мм]`, у акта номера нет), под ним вид договора. */
    private function heading(string $title, string $sub, ?array $number = null): void
    {
        $this->d->para(Docx::run($title, ['b' => true]).($number ? Docx::inline($number[0], $number[1]) : ''), ['align' => 'center', 'keep' => true]);
        $this->d->para(Docx::run($sub, ['b' => true]), ['align' => 'center', 'keep' => true, 'after' => 160]);
    }

    /** «г. Москва» слева, «____ г.» у правого поля (дату договора пишут рукой). */
    private function cityDate(float $cityMm, ?string $date, float $dateMm): void
    {
        $this->d->para(Docx::run('г. ').Docx::inline($this->doc->city(), $cityMm).Docx::tab().Docx::inline($date, $dateMm).Docx::run("\u{00a0}г."),
            ['tabs' => [['right', Docx::WIDTH]], 'align' => 'left', 'after' => 160]);
    }

    /** Покупатель в преамбуле: организация — её вводной, человек — «гражданин РФ ____, именуемый в дальнейшем «Покупатель»». */
    private function buyerIntro(float $nameMm): string
    {
        $b = $this->doc->buyer;
        if ($this->doc->isCompany($b)) {
            // Руководителя не знаем — «действует ____» линией, а не «действует ,».
            if ($b->kind !== PartyKind::Entrepreneur && ! $b->signed_by && ! ($b->director_full ?: $b->director)) {
                return Docx::value($b->full_name ?: $b->title()).self::t(', именуемое в дальнейшем «Покупатель», в лице ').Docx::inline(null, 60)
                    .self::t(', действующего на основании ').Docx::value($b->director_basis ?: 'Устава');
            }

            // Вводная `DkpDocument::companyIntro` по кускам: жёлтым в Word — только данные покупателя, не слова договора.
            $name = Docx::value($b->full_name ?: $b->title());
            if ($b->kind === PartyKind::Entrepreneur) {
                return $name.self::t(', именуемый в дальнейшем «Покупатель»');
            }
            $basis = Docx::value($b->director_basis ?: 'Устава');

            return $name.self::t(', именуемое в дальнейшем «Покупатель», ').($b->signed_by
                ? self::t('в лице ').Docx::value($b->signed_by).self::t(', действующего на основании ').$basis
                : self::t('от имени которого на основании ').$basis.self::t(' действует ').Docx::value($b->director_full ?: $b->director));
        }

        return self::t($this->doc->citizen($b).' ').Docx::inline($b?->name, $nameMm).self::t(', '.$this->doc->ending($b, 'именуем', 'ый', 'ая').' в дальнейшем «Покупатель»');
    }

    /** Строка реквизитов покупателя («ИНН/КПП 7727…/7727…», «р/с … в …»): подпись — словами договора, значение — данными сделки. */
    private static function requisiteLine(string $line): string
    {
        return preg_match('~^(Юридический/почтовый адрес: |Адрес: |ОГРНИП |ОГРН |ИНН/КПП |ИНН |р/с |к/с |БИК )(.*)$~u', $line, $m)
            ? self::t($m[1]).Docx::value($m[2]) : Docx::value($line);
    }

    /** Таблица ТС договора и акта: марка, VIN, год, цвет, (Э)ПТС. */
    private function car(): void
    {
        $pts = $this->doc->pts();
        $this->d->car([
            ['Марка, модель ТС', $this->doc->carName()],
            ['Идентификационный номер (VIN)', $this->doc->offer->vin],
            ['Год изготовления ТС', $this->doc->offer->year ? (string) $this->doc->offer->year : null],
            ['Цвет', $this->doc->color()],
            [$pts && $pts['kind'] === 'ЭПТС' ? 'ЭПТС' : 'Серия, № ПТС', $pts['text'] ?? null],
        ], Docx::WIDTH * 0.42);
    }

    /** Строки абзацами: `['p', текст]` — пункт, `['sec', текст]` — заголовок раздела. */
    private function lines(array $items): void
    {
        foreach ($items as [$kind, $text]) {
            $kind === 'sec' ? $this->d->sec($text) : $this->d->p(self::t($text));
        }
    }

    /** Подпись «________/Кузнецов А.В./»: линия под ручку и расшифровка в косых чертах (не знаем — линией). */
    private function signLine(?Party $p, bool $ours = false): string
    {
        return Docx::gap((int) round(40 / Docx::nbsp())).Docx::run('/').self::req($this->doc->signShort($p), 30, ! $ours).Docx::run('/');
    }

    /**
     * Значение в реквизитах сторон (последний раздел договора и подписи акта): вписано — обычным текстом слева, без подчёркивания
     * и пробелов по краям (18.12.2026, владелец: «там, где реквизиты, подчёркивания не надо и по центру не надо, просто слева»);
     * не знаем — линия под ручку, как в тексте договора.
     */
    private static function req(?string $value, float $mm, bool $deal = true): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return Docx::gap((int) round($mm / Docx::nbsp()));
        }

        // Наш директор (ПРАЙМ, Р.О.С.) — постоянные данные, не жёлтым.
        return $deal ? Docx::value($value) : self::t($value);
    }
}

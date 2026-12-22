<?php

namespace App\Offers\Dkp;

use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DkpDocument;
use App\Support\Soffice;
use Illuminate\Support\Facades\Cache;

/**
 * Договор сделки файлом — одна дверь (18.12.2026): Word собирает `Docx` по тексту вида договора (`DealContract::form`: `owner` —
 * собственник физлицу, `prime` — ПРАЙМ с договором комиссии, `ros` — Р.О.С.), PDF — LibreOffice из того же Word, поэтому PDF и
 * Word одинаковые. Файлы не хранятся: собираются из данных сделки, PDF — кэш по отпечатку разметки (`fingerprint`) на сутки.
 */
final class Contract
{
    /** Договор собранным; `marks` — данные сделки жёлтым (только Word на скачивание, `Docx::$marks`), `lines` — линии под вписанным. */
    public static function build(Deal $deal, bool $marks = false, bool $lines = true): Docx
    {
        $doc = self::document($deal);
        [$wasMarks, $wasLines] = [Docx::$marks, Docx::$lines];
        [Docx::$marks, Docx::$lines] = [$marks, $lines];
        try {
            return match ($doc->form()) {
                'owner' => (new OwnerText($doc))->build(),
                'prime' => (new PrimeText($doc))->build(),
                default => (new RosText($doc))->build(),
            };
        } finally {
            // Воркер Octane живёт дальше — флаги не держим.
            [Docx::$marks, Docx::$lines] = [$wasMarks, $wasLines];
        }
    }

    public static function document(Deal $deal): DkpDocument
    {
        return new DkpDocument(DealContract::for($deal)->load(['seller', 'buyer.party', 'deal.offer.car', 'deal.buyer']));
    }

    public static function docx(Deal $deal, bool $marks = true, bool $lines = true): string
    {
        return self::build($deal, $marks, $lines)->bytes(self::document($deal)->title());
    }

    /** Отпечаток собранного договора: с ним сверяется исправленный (`ContractEdit::stale`) и кэш PDF. */
    public static function fingerprint(Deal $deal): string
    {
        return sha1(self::build($deal)->xml());
    }

    /**
     * PDF договора. Ключ кэша — разметка и версия оболочки (`shell.docx`, `metrics.json`): поменяли стили или колонтитул — PDF
     * собираются заново. LibreOffice ест ~200 МБ, поэтому сборки идут по одной на сервер (замок `dkp-soffice`, ждём до минуты);
     * дождались — кэш смотрим снова: тот же договор мог собрать сосед.
     */
    public static function pdf(Deal $deal, bool $lines = true): string
    {
        $d = self::build($deal, lines: $lines);
        $key = self::pdfKey($d);
        if (is_string($pdf = Cache::get($key))) {
            return $pdf;
        }

        return Cache::lock('dkp-soffice', 120)->block(60, function () use ($d, $deal, $key) {
            if (is_string($pdf = Cache::get($key))) {
                return $pdf;
            }
            $pdf = Soffice::convert($d->bytes(self::document($deal)->title(), pdf: true), 'docx', 'pdf');
            Cache::put($key, $pdf, now()->addDay());

            return $pdf;
        });
    }

    /** Ключ кэша PDF: разметка договора и версия оболочки пакета. */
    public static function pdfKey(Docx $d): string
    {
        static $shell = null;
        $shell ??= sha1_file(resource_path('docs/dkp/shell.docx')).sha1_file(resource_path('docs/dkp/metrics.json'));

        return 'dkp-pdf:'.sha1($d->pdfXml().$shell);
    }
}

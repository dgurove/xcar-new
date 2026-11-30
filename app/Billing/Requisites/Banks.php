<?php

namespace App\Billing\Requisites;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Справочник БИК ЦБ (30.11.2026): ED807 с cbr.ru раз в сутки в таблицу `banks` (`banks:import`). По БИК из карточки организации —
 * название банка и корр. счёт (`ReadCard`): точнее OCR, и счёт проверяется ключом по настоящему БИК.
 */
final class Banks
{
    private const URL = 'https://www.cbr.ru/s/newbik';

    /** @return array{name: string, corr_account: ?string, city: ?string}|null */
    public static function find(string $bik): ?array
    {
        $row = Checksum::bik($bik) ? DB::table('banks')->where('bik', $bik)->first() : null;

        return $row ? ['name' => $row->name, 'corr_account' => $row->corr_account, 'city' => $row->city] : null;
    }

    /** Скачать и записать весь справочник; сколько банков. */
    public static function import(): int
    {
        $zip = tempnam(sys_get_temp_dir(), 'bik');
        try {
            Http::timeout(60)->sink($zip)->get(self::URL)->throw();
            $a = new ZipArchive;
            if ($a->open($zip) !== true || $a->numFiles < 1) {
                throw new RuntimeException('Справочник БИК: не архив');
            }
            $xml = (string) $a->getFromIndex(0);
            $a->close();
        } finally {
            @unlink($zip);
        }
        $rows = self::parse($xml);
        if (count($rows) < 100) {
            throw new RuntimeException('Справочник БИК: банков '.count($rows));
        }
        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('banks')->upsert($chunk, ['bik'], ['name', 'corr_account', 'city', 'updated_at']);
            }
        });

        return count($rows);
    }

    /** @return list<array{bik: string, name: string, corr_account: ?string, city: ?string, updated_at: string}> */
    public static function parse(string $xml): array
    {
        $r = new XMLReader;
        $r->XML($xml);
        $rows = [];
        $now = now()->toDateTimeString();
        $cur = null;
        while ($r->read()) {
            if ($r->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            match ($r->localName) {
                'BICDirectoryEntry' => $cur = (string) $r->getAttribute('BIC'),
                'ParticipantInfo' => $cur && $rows[$cur] = ['bik' => $cur, 'name' => self::name((string) $r->getAttribute('NameP')),
                    'corr_account' => null, 'city' => $r->getAttribute('Nnp') ?: null, 'updated_at' => $now],
                'Accounts' => $cur && isset($rows[$cur]) && $r->getAttribute('RegulationAccountType') === 'CRSA' && $r->getAttribute('AccountStatus') !== 'ACDL'
                    && $rows[$cur]['corr_account'] = (string) $r->getAttribute('Account'),
                default => null,
            };
        }

        return array_values(array_filter($rows, fn ($row) => Checksum::bik($row['bik']) && $row['name'] !== ''));
    }

    /** «Филиал "Центральный" Банка ВТБ (ПАО)» → кавычки ёлочками. */
    private static function name(string $name): string
    {
        return mb_substr(CardText::quotes($name), 0, 200);
    }
}

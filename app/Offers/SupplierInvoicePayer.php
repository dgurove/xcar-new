<?php

namespace App\Offers;

use App\Billing\Robot;
use App\Billing\Seller;
use App\Cars\Car;
use App\Cars\Sources\Collect;
use App\Mail\Attachment;
use App\Mail\Extraction\DocumentText;
use App\Offers\Actions\ChangeDealScheme;
use App\Offers\Actions\SchemeFollowsVat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * На кого поставщик выставил счёт за машину — это и есть схема (12.12.2026, владелец по ГАЗ 2824NE 8192/046/06667/26: Альфа выставила
 * счёт Хайрулаеву без НДС, он оплатил Альфе, а сделка стояла через Р.О.С.; «система должна сама менять схему»). Плательщик — наше юрлицо
 * (ИНН или имя: распознанный скан пишет «000 "P.0.C."» латиницей) — ПРАЙМ / Р.О.С.; кто-то другой (покупатель) — «Напрямую». Читается,
 * когда документы машины прочитаны (`Collect`), счёт — свежий от поставщика после начала сделки. Сама схема — только пока по деньгам не
 * двигались (`SchemeFollowsVat::canFollow`), иначе строкой в «Историю» (`SchemeFollowsVat::note`). Ставка НДС схему поперёк счёта
 * не двигает (`SchemeFollowsVat` спрашивает `latest`): напрямую Альфе с НДС — норма (владелец).
 */
final class SupplierInvoicePayer
{
    private const OURS_NAME = '/(?<![\p{L}])[РP]\.?\s*[ОO0]\.?\s*[СC](?![\p{L}])|ПРАЙМ|PRIME/ui';

    /**
     * Плательщик из текста счёта: строка «Плательщик …» и ИНН рядом.
     *
     * @return array{name: string, inn: ?string}|null
     */
    public static function of(string $text): ?array
    {
        if (! preg_match('/Плательщик\s*:?\s*([^\n]{2,160}?)(?=\s+ИНН|\s{2,}|\n|$)/u', $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $name = trim($m[1][0], " \t\"'«»:");
        if ($name === '' || preg_match('/^(ИНН|Адрес|Банк)/ui', $name)) {
            return null;
        }
        $after = substr($text, $m[1][1], 400);
        $inn = preg_match('/ИНН(?:\s*\/\s*КПП)?\s*:?\s*(\d{10,12})/u', $after, $i) && ! preg_match('/^0+$/', $i[1]) ? $i[1] : null;

        return ['name' => $name, 'inn' => $inn];
    }

    /** Наше юрлицо-плательщик: Р.О.С. или ПРАЙМ; иначе null. */
    public static function ours(array $payer): ?Seller
    {
        foreach ([Seller::Ros, Seller::Prime] as $seller) {
            if ($payer['inn'] && $payer['inn'] === (string) ($seller->config()['inn'] ?? '')) {
                return $seller;
            }
        }
        if (preg_match(self::OURS_NAME, $payer['name'], $m)) {
            return preg_match('/ПРАЙМ|PRIME/ui', $m[0]) ? Seller::Prime : Seller::Ros;
        }

        return null;
    }

    /**
     * Свежий счёт поставщика за машину по сделке: вложение его письма после начала сделки, где есть плательщик.
     *
     * @return array{name: string, inn: ?string, at: Carbon, ours: ?Seller}|null
     */
    public static function latest(Deal $deal): ?array
    {
        $car = $deal->offer?->carRecord();
        if (! $car) {
            return null;
        }
        $found = null;
        // С начала продажи машины, а не этой сделки: переприём (`CarryDeal`) моложе уже пришедшего счёта.
        $since = $deal->since();
        foreach (Collect::files($car) as $file) {
            if (! $file instanceof Attachment || $file->isPhoto() || ! ($message = $file->message) || ! $message->isFromVendor()) {
                continue;
            }
            $at = $message->date_at ?? $message->created_at;
            if (! $at || $at->lt($since) || ($found && ! $at->gt($found['at']))) {
                continue;
            }
            $text = $file->isImage() ? DocumentText::cached($file) : DocumentText::layer($file);
            if (! $text || ! preg_match('/сч[её]т/ui', $text) || ! SupplierVat::saleDocument($text) || ! ($payer = self::of($text))) {
                continue;
            }
            $found = $payer + ['at' => $at, 'ours' => self::ours($payer)];
        }

        return $found;
    }

    /** Документы машины прочитаны (`Collect`) — схема идёт за плательщиком свежего счёта поставщика. */
    public static function onDocuments(Car $car): void
    {
        try {
            $offer = $car->offer;
            $deal = $offer ? Deal::where('offer_id', $offer->id)->active()->latest('id')->first() : null;
            // Реквизиты поставщику выбрал человек (`ChooseRequisites`) — схема железная, счёт её не двигает.
            if (! $deal || $deal->scheme_fixed_at || $deal->isGarage() || $deal->isAuction() || $deal->isParallel() || ! ($payer = self::latest($deal))) {
                return;
            }
            $deal->setRelation('offer', $offer);
            $now = $deal->schemeOf();
            $want = $payer['ours'] ? ($payer['ours'] === Seller::Ros ? DealScheme::Ros : DealScheme::Prime) : DealScheme::Insurer;
            if ($want->paysCar() === $now->paysCar() || ! in_array($now, [DealScheme::Insurer, DealScheme::Prime, DealScheme::Ros], true)
                || ! in_array($want, DealScheme::casesFor($offer->vendor, $offer), true)) {
                return;
            }
            $who = $offer->vendor?->name ?? 'поставщика';
            if (SchemeFollowsVat::canFollow($deal)) {
                $why = 'по счёту '.$who.' '.$payer['at']->format('d.m').' на '.$payer['name'];
                app(ChangeDealScheme::class)($deal, $want, Robot::user(), true, $why);
                \App\Notifications\Notify::toDeals(\App\Notifications\DealEventNotice::schemeAuto($deal, $now, $want, $why));

                return;
            }
            SchemeFollowsVat::note($deal, 'Счёт '.$who.' выставлен на '.$payer['name'].', сделка '.($now->paysCar() ? 'через '.$now->short() : 'напрямую').', схему не меняли: по деньгам уже двигались');
        } catch (Throwable $e) {
            Log::warning('Схема по плательщику счёта поставщика не встала', ['car' => $car->id, 'error' => $e->getMessage()]);
        }
    }
}

<?php

namespace App\Offers\Documents;

use App\Billing\FeeGate;
use App\Offers\Deal;
use App\Support\ShowMemo;
use App\Workflow\Requirement;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Документ об оплате одним PDF (10.11.2026, владелец: первая оплата по счёту Альфы через систему — менеджер прислал два фото
 * чека кассы; «из двух фоток, как с паспортом, формировался пдф, который мы отправим страховой»; «не всегда сфотографировать,
 * иногда это файл, иногда скан»). Что приложили на шаге оплаты (менеджер или админ за него — `Workflow\Requirement`, файлы
 * `files`): снимки и сканы — по листу A4, как держали телефон (`ScanImage`); PDF — подклеиваются целиком (`pdfunite`, нет его
 * — листами-картинками). Уходит вложением письма шага «Подтверждение оплаты» (`MailController`), в CRM — «Документ об оплате, PDF».
 */
final class PaymentProofPdf
{
    /** Ответ менеджера на шаге оплаты с документом; прежнее название — в ответах до 10.11.2026. */
    public const EXITS = ['Оплатил, документ приложен', 'Платёжное поручение приложено'];

    /** Просьба шага оплаты с файлами: открытая (приложили, шаг ещё не нажат) или последняя пройденная «Оплатил…». */
    public static function requirement(Deal $deal): ?Requirement
    {
        $open = $deal->openRequirement;
        $files = $open?->stage?->isPayStep() && $open->getMedia('files')->isNotEmpty();
        if ($files && ! FeeGate::isStep($open->stage)) {
            return $open;
        }
        // Документ за ТС — раньше документа за подбор: чек подбора поставщику не показываем (25.12.2026, шаг «Оплата подбора» у Альфы).
        $done = ShowMemo::get('payment-proof:'.$deal->id, fn () => Requirement::with('stage')->where('deal_id', $deal->id)->whereNotNull('done_at')
            ->whereIn('answer->exit', self::EXITS)->latest('done_at')->get()->sortBy(fn (Requirement $r) => FeeGate::isStep($r->stage) ? 1 : 0)->first());

        return $files && (! $done || FeeGate::isStep($done->stage)) ? $open : $done;
    }

    /** @return Collection<int, Media> */
    public static function files(Deal $deal): Collection
    {
        return self::requirement($deal)?->getMedia('files')->sortBy('order_column')->values() ?? collect();
    }

    /**
     * Лист доложен после ответа шага (`AddPaymentProof`, 18.12.2026): лёг позже ответа (минута запаса — «Приложить» и ответ шага
     * одним запросом), а до него в просьбе уже были листы. Такой лист уходит поставщику сам по себе (`late`), менеджер убирает его
     * сам (`RemoveManagerFile`).
     */
    public static function isLate(Requirement $req, Media $media): bool
    {
        $edge = $req->done_at?->copy()->addMinute();

        return $edge && (int) $media->model_id === $req->id && $media->created_at?->gt($edge)
            && $req->getMedia('files')->contains(fn (Media $m) => $m->id !== $media->id && $m->created_at?->lte($edge));
    }

    /** Доложенные после ответа шага листы, по порядку. @return Collection<int, Media> */
    public static function late(Deal $deal): Collection
    {
        $req = self::requirement($deal);

        return $req?->done_at ? self::files($deal)->filter(fn (Media $m) => self::isLate($req, $m))->values() : collect();
    }

    /** null — нечего собрать. Сборка — `ScanBundle`, та же у подписанного договора. */
    public static function render(Deal $deal): ?string
    {
        return ScanBundle::pdf(self::files($deal));
    }

    /** «Оплата 0790-046-09068-26.pdf» — по номеру убытка, без него — по номеру предложения. */
    public static function fileName(Deal $deal): string
    {
        // Название и марка с моделью, без номера убытка (24.11.2026, владелец: «номера убытков мы не пишем нигде, марку модель
        // там просто и всё»).
        return \App\Media\PhotosPdf::fileName('Документ об оплате', $deal->offer?->title());
    }
}

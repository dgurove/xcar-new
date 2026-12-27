<?php

namespace App\Offers\Actions;

use App\Offers\Deal;
use App\Offers\LetterAnswer;
use App\Offers\OfferEventType;
use App\Offers\OfferTabs;
use App\Offers\ReplyReview;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Старые письма, где читать уже нечего, закрываются сами (27.12.2026, владелец: «старые закрывать самим, свежие Алина читает списком»): тема
 * «просто прочитать», «пишут не нам» или «файлы» (`LetterTopic::justRead`), письму больше 14 дней, машину уже забрали. Просьбу, вопрос,
 * отказ, счёт, контакты и то, что вернулось от менеджера (`asked_at`), не трогаем никогда. Письмо и файлы остаются в переписке, в «Истории»
 * — строка. Раз в сутки — `letters:close-old`.
 */
final class CloseOldLetters
{
    public const DAYS = 14;

    /** @return Collection<int, ReplyReview> */
    public static function due(): Collection
    {
        return ReplyReview::pending()->whereNull('asked_at')->whereHas('deal', fn ($q) => $q->active())
            ->whereHas('message', fn ($q) => $q->where('date_at', '<', now()->subDays(self::DAYS)))
            ->with(['message.attachments', 'offer.vendor', 'offer.car', 'deal'])->get()
            ->filter(fn (ReplyReview $r) => $r->offer && self::fits($r))->sortBy(fn (ReplyReview $r) => $r->message->date_at)->values();
    }

    private static function fits(ReplyReview $r): bool
    {
        return $r->topic()->justRead() && LetterAnswer::pickedAt($r->offer, $r->deal) !== null;
    }

    public function __invoke(): int
    {
        $n = 0;
        foreach (self::due()->groupBy('deal_id') as $dealId => $rows) {
            try {
                $n += DB::transaction(function () use ($dealId, $rows) {
                    $deal = Deal::with('offer')->whereKey($dealId)->lockForUpdate()->first();
                    // Под замком и заново: тему могли поправить, пока шёл список.
                    $rows = ReplyReview::pending()->whereNull('asked_at')->whereIn('id', $rows->pluck('id'))->with(['message.attachments', 'offer.vendor', 'offer.car', 'deal'])->get()->filter(fn (ReplyReview $r) => self::fits($r));
                    $done = $rows->isEmpty() || ! $deal?->isActive() ? 0 : ReplyReview::finish($rows, null);
                    if ($done) {
                        ReplyReview::settleStep($deal);
                        $deal->offer->log(OfferEventType::Note, null, ['text' => ($done > 1 ? 'Письма поставщика закрыты сами' : 'Письмо поставщика закрыто само').': просьб нет, больше '.self::DAYS.' дней, ТС забрали']);
                    }

                    return $done;
                });
            } catch (Throwable $e) {
                Log::warning('letters: старые письма сделки не закрылись', ['deal' => $dealId, 'error' => $e->getMessage()]);
            }
        }
        $n && OfferTabs::forget();

        return $n;
    }
}

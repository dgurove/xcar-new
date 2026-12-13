<?php

namespace App\Tasks\Sources;

use App\Billing\Bank\Transaction;
use App\Mail\Boxes;
use App\Mail\Scope;
use App\Offers\Estimate;
use App\Offers\InterestState;
use App\Purchases\Purchase;
use App\Purchases\PurchaseState;
use App\Tasks\Draft;
use App\Tasks\Kind;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Пачки (13.12.2026, владелец: «по предложениям до сделки мы ждём, закупочную нам присылают — там только пачки у Андрея»): работа
 * до сделки одной строкой с числом, открывает свою вкладку. Срок — по самой давней машине внутри (норма вида от её входа во
 * вкладку): есть просроченная — красное. Числа — из готовой раскладки (`offer_tab_index`), как числа колеса.
 */
final class Batches
{
    /** Вкладка колеса → вид, слова «N …» по числу. */
    private const TABS = [
        'unpriced' => [Kind::BatchUnpriced, ['Оценить %d предложение', 'Оценить %d предложения', 'Оценить %d предложений']],
        'priced' => [Kind::BatchPriced, ['Опубликовать %d предложение', 'Опубликовать %d предложения', 'Опубликовать %d предложений']],
        'refused' => [Kind::BatchRefused, ['Решить по отказам: %d', 'Решить по отказам: %d', 'Решить по отказам: %d']],
        'auction' => [Kind::BatchAuction, ['На аукцион: %d', 'На аукцион: %d', 'На аукцион: %d']],
    ];

    /** @return list<Draft> */
    public static function drafts(): array
    {
        $out = [];
        foreach (self::TABS as $tab => [$kind, $words]) {
            $row = DB::table('offer_tab_index as i')->join('offers as o', 'o.id', '=', 'i.offer_id')->where('i.kind', 'offer')->where('i.tab', $tab)
                ->selectRaw('count(*) as n, min(coalesce(o.tab_at, o.updated_at)) as since')->first();
            if ($row && $row->n > 0) {
                $out[] = self::batch($kind, self::words($words, (int) $row->n), (int) $row->n, $row->since, '/offers?preset='.$tab);
            }
        }

        // «Проверить N оценок»: ответы менеджеров, что ждут решения (`Estimate::needsDecision`, лаймовый бейдж «На оценке» и «Оцененных»).
        $estimates = Estimate::query()->needsDecision()->whereIn('offer_id', DB::table('offer_tab_index')->where('kind', 'offer')->whereIn('tab', ['estimating', 'priced'])->select('offer_id'))
            ->selectRaw('count(distinct offer_id) as n, min(offer_estimates.updated_at) as since')->first();
        if ($estimates && $estimates->n > 0) {
            $n = (int) $estimates->n;
            $out[] = self::batch(Kind::BatchEstimates, self::words(['Проверить оценки: %d предложение', 'Проверить оценки: %d предложения', 'Проверить оценки: %d предложений'], $n), $n,
                $estimates->since, '/offers?preset=estimating');
        }

        // «Выбрать подтверждения»: «Есть подтверждения», приём закрыт — выбрать (шаг «Выбор подтверждения», срок шага 1 д). Черновики
        // после приёма без подтверждений стоят на том же шаге — это «Без подтверждений», не здесь.
        $bids = DB::table('offer_tab_index as i')->join('offers as o', 'o.id', '=', 'i.offer_id')
            ->leftJoin('offer_positions as p', fn ($j) => $j->on('p.offer_id', '=', 'o.id')->where('p.track', 'sale'))
            ->where('i.kind', 'offer')->where('i.tab', 'bids')->where('o.bids_close_at', '<=', now())
            ->selectRaw('count(distinct o.id) as n, min(o.bids_close_at) as since, min(p.deadline_at) as due')->first();
        if ($bids && $bids->n > 0) {
            $n = (int) $bids->n;
            $out[] = self::batch(Kind::BatchBids, self::words(['Выбрать подтверждение: %d машина', 'Выбрать подтверждения: %d машины', 'Выбрать подтверждения: %d машин'], $n), $n,
                $bids->since, '/offers?preset=bids', $bids->due);
        }

        // «Без подтверждений» — пришедшие за неделю (старее — решают сами, список держат пустым).
        $done = DB::table('offer_tab_index as i')->join('offers as o', 'o.id', '=', 'i.offer_id')->where('i.kind', 'offer')->where('i.tab', 'done')
            ->where('o.tab_at', '>=', now()->subDays(7))->selectRaw('count(*) as n, min(o.tab_at) as since')->first();
        if ($done && $done->n > 0) {
            $out[] = self::batch(Kind::BatchDone, 'Без подтверждений: '.$done->n, (int) $done->n, $done->since, '/offers?preset=done');
        }

        // «Отклики галереи»: новый интерес менеджера к машине, что сейчас в галерее (окно не кончилось; прошлые отклики не копим).
        $gallery = DB::table('interests as x')->join('offers as o', 'o.id', '=', 'x.offer_id')->where('x.state', InterestState::New->value)
            ->where('o.gallery_until', '>', now())->whereNotIn('o.state', ['archived', 'cancelled', 'sold', 'delivered', 'garage'])
            ->selectRaw('count(distinct x.offer_id) as n, min(x.created_at) as since')->first();
        if ($gallery && $gallery->n > 0) {
            $out[] = self::batch(Kind::BatchGallery, 'Отклики галереи: '.$gallery->n, (int) $gallery->n, $gallery->since, '/gallery?preset=interest');
        }

        // Закупка с закрытым приёмом — выбрать цены, каждая своей строкой.
        foreach (Purchase::where('state', PurchaseState::Open)->where('offers_close_at', '<', now())->get() as $purchase) {
            $out[] = new Draft(key: 'batch:purchase:'.$purchase->id, kind: Kind::BatchPurchase, title: 'Закупка №'.$purchase->number.': выбрать цены',
                since: $purchase->offers_close_at, action: ['label' => 'Открыть', 'href' => '/purchases/'.$purchase->number, 'batch' => true]);
        }

        if (($mail = Boxes::registerCount(Scope::Offers)) > 0) {
            $out[] = self::batch(Kind::BatchMail, 'Завести из писем: '.$mail, $mail, null, '/offers/from-mail', ownDue: false);
        }

        $statement = Transaction::where('state', Transaction::UNMATCHED)->selectRaw('count(*) as n, min(created_at) as since')->first();
        if ($statement && $statement->n > 0) {
            $out[] = self::batch(Kind::BatchStatement, 'Разнести поступления: '.$statement->n, (int) $statement->n, $statement->since, '/settings/bank/statement');
        }

        return $out;
    }

    private static function batch(Kind $kind, string $title, int $count, mixed $since, string $href, mixed $due = null, bool $ownDue = true): Draft
    {
        return new Draft(key: 'batch:'.$kind->value, kind: $kind, title: $title, since: $since ? Carbon::parse($since) : null,
            stepDue: $due ? Carbon::parse($due) : null, action: ['label' => 'Открыть', 'href' => $href, 'batch' => true], count: $count);
    }

    /** «1 предложение», «2 предложения», «5 предложений». @param array{string, string, string} $forms */
    private static function words(array $forms, int $n): string
    {
        $mod10 = $n % 10;
        $mod100 = $n % 100;
        $i = $mod10 === 1 && $mod100 !== 11 ? 0 : ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 10 || $mod100 >= 20) ? 1 : 2);

        return sprintf($forms[$i], $n);
    }
}

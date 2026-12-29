<?php

namespace App\Workflow;

use App\Billing\FeeGate;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferEvent;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Support\ShowMemo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Путь предложения по ветке маршрута, как трекинг заказа: пройденные блоки по журналу (`StageEntered`), текущий,
 * впереди — пока путь однозначен. Одно место на редактор CRM, сделку и кабинет менеджера («Путь сделки»).
 */
final class Path
{
    public const DONE = 'done';

    public const CURRENT = 'current';

    public const NEXT = 'next';

    /**
     * @param  ?Carbon  $since  журнал с этой даты (кабинет менеджера — с начала сделки)
     * @return Collection<int, array{block: Block, state: string, at: ?Carbon, stages: Collection, left: Collection}>
     */
    public static function for(Offer $offer, Track $track, ?Carbon $since = null): Collection
    {
        $position = $offer->position($track);
        if (! $position) {
            return collect();
        }
        $journal = self::journal($offer, $track, $since);
        $blocks = self::ladder($position->stage, $journal->pluck('block')->all(), $offer->deal);
        $passed = true;

        return $blocks->map(function (Block $block) use (&$passed, $position, $journal) {
            $current = $block->id === $position->stage->block_id;
            // Конечный этап (выходов нет — «Сделка закрыта») не ждёт действия: он пройден, галочкой, а не текущим.
            $final = $current && $position->stage->exits->isEmpty();
            $state = $final ? self::DONE : ($current ? self::CURRENT : ($passed ? self::DONE : self::NEXT));
            if ($current) {
                $passed = false;
            }
            $stages = $journal->where('block', $block->name)->values();
            // Пройденный блок строками решений (24.11.2026, владелец: «что решили — никак не посмотреть»): этап и выход, которым из
            // него ушли, — следующая запись журнала (как подпункты `Substeps`): исход, что решили, кто и когда.
            $left = $journal->filter(fn ($e) => $e['block'] === $block->name)->keys()->map(fn ($i) => ['entry' => $journal[$i], 'next' => $journal[$i + 1] ?? null])->values();

            return [
                'block' => $block,
                'state' => $state,
                // Когда в блок вошли: у текущего — по позиции, у пройденного — первый вход по журналу.
                'at' => $current ? $position->block_entered_at : ($stages->first()['at'] ?? null),
                'stages' => $stages,
                'left' => $left,
            ];
        });
    }

    /**
     * Этапы, в которые входило предложение, по порядку: блок, этап, выход, которым пришли, откуда, дата. Вход в
     * этап, где уже были, сматывает журнал до прежнего входа: отменённые и пройденные зря шаги из пути пропадают
     * (в «Истории» они остаются), и вернувшийся назад блок не стоит галочкой впереди текущего.
     *
     * @return Collection<int, array{at: Carbon, block: string, stage: ?string, stage_id: ?int, from: ?string, from_id: ?int, exit: ?string, user_id: ?int, raw_exit: ?string, what: list<string>, for: ?string}>
     */
    public static function journal(Offer $offer, Track $track, ?Carbon $since = null, ?Deal $parallel = null): Collection
    {
        return ShowMemo::get('path-journal:'.$offer->id.':'.$track->value.':'.$since?->getTimestamp().':'.$parallel?->id, fn () => self::readJournal($offer, $track, $since, $parallel));
    }

    private static function readJournal(Offer $offer, Track $track, ?Carbon $since, ?Deal $parallel): Collection
    {
        // Параллельная сделка (07.11.2026) — свой путь: её теневые шаги, а не шаги машины (`Offers\Parallels::enter`). Была
        // главной, пока на другого не переключили, — до переключения её путь и есть путь машины.
        $demoted = $parallel ? $offer->events()->where('type', OfferEventType::Parallel)->where('payload->do', 'taken')
            ->where('payload->main', $parallel->id)->reorder()->orderBy('id')->value('created_at') : null;
        $entries = $offer->events()
            ->when(! $parallel, fn ($q) => $q->where('type', OfferEventType::StageEntered))
            ->when($parallel, fn ($q) => $q->where(fn ($w) => $w
                ->where(fn ($p) => $p->where('type', OfferEventType::Parallel)->whereIn('payload->do', ['given', 'stage'])->where('payload->deal', $parallel->id))
                ->when($demoted, fn ($w) => $w->orWhere(fn ($m) => $m->where('type', OfferEventType::StageEntered)->where('created_at', '<', $demoted)))))
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))->reorder()->orderBy('id')->get();

        return self::build($entries, $track);
    }

    /**
     * Журналы продажи с начала сделки для списка сделок — одним запросом на все (20.12.2026: «Сделки» сайта читали журнал на
     * каждую строку, `Turn::since`). Кладёт в тот же `ShowMemo`, что `journal`; параллельные идут своим путём — их не трогаем.
     *
     * @param  iterable<Deal>  $deals
     */
    public static function primeSale(iterable $deals): void
    {
        if (! ShowMemo::on()) {
            return;
        }
        $deals = collect($deals)->filter(fn (Deal $d) => $d->offer && $d->created_at);
        if ($deals->isEmpty()) {
            return;
        }
        $events = OfferEvent::whereIn('offer_id', $deals->pluck('offer_id')->unique()->values())->where('type', OfferEventType::StageEntered)
            ->where('created_at', '>=', $deals->min('created_at'))->orderBy('id')->get()->groupBy('offer_id');
        foreach ($deals as $d) {
            ShowMemo::get('path-journal:'.$d->offer->id.':'.Track::Sale->value.':'.$d->created_at->getTimestamp().':',
                fn () => self::build($events->get($d->offer_id, collect())->filter(fn ($e) => $e->created_at->gte($d->created_at))->values(), Track::Sale));
        }
    }

    /** Журнал из записей входа в этап (по номеру): пути ветки, откаты сматывают. */
    private static function build(Collection $entries, Track $track): Collection
    {
        $entries = $entries->filter(fn ($e) => ($e->payload['track'] ?? Track::Sale->value) === $track->value && ($e->payload['block'] ?? null));
        $journal = [];
        foreach ($entries as $e) {
            $p = $e->payload;
            // `what` — что решили выходом (`ExitWhat`, с 24.11.2026; платёжка — и в прежних `fields`), `for` — нажал сотрудник за менеджера.
            $what = $p['what'] ?? collect($p['fields'] ?? [])->map(fn ($v, $k) => $k.': '.$v)->values()->all();
            $entry = ['at' => $e->created_at, 'block' => $p['block'], 'stage' => $p['to'] ?? null, 'stage_id' => $p['to_id'] ?? null,
                'from' => $p['from'] ?? null, 'from_id' => $p['from_id'] ?? null, 'exit' => $p['label'] ?? $p['exit'] ?? null, 'user_id' => $e->user_id,
                'raw_exit' => $p['exit'] ?? null, 'what' => (array) $what, 'for' => $p['for'] ?? null, 'undo' => ($p['undo'] ?? true) !== false];
            // Снова в этапе, где уже были (откат, «Оплата не поступила», «Отказываюсь»), — всё после прежнего входа
            // из пути уходит. Откат оставляет прежний вход (с ним и выход, которым пришли тогда, — его и отменит
            // следующий откат), обычный возврат — новый: отменять надо уже его («Оплата не поступила»).
            for ($i = count($journal) - 1; $i >= 0; $i--) {
                $same = $entry['stage_id'] && $journal[$i]['stage_id'] ? $journal[$i]['stage_id'] === $entry['stage_id'] : $journal[$i]['stage'] === $entry['stage'];
                if ($same) {
                    array_splice($journal, empty($p['back']) ? $i : $i + 1);
                    if (! empty($p['back'])) {
                        continue 2;
                    }
                    break;
                }
            }
            $journal[] = $entry;
        }

        return collect($journal);
    }

    private const MAP = 'workflow-blocks:';

    /**
     * Этапы маршрута с выходами, если лестница их в этом запросе уже прочитала (29.12.2026: страница сделки читала один маршрут
     * пятью выборками); нет — null, спрашивающий берёт своей выборкой. Порядок — блоки, в них этапы.
     *
     * @return Collection<int, Stage>|null
     */
    public static function readStages(int $workflowId): ?Collection
    {
        return ShowMemo::has(self::MAP.$workflowId) ? ShowMemo::get(self::MAP.$workflowId, fn () => null)->flatMap->stages->values() : null;
    }

    /**
     * Лестница: позади — где предложение было по журналу, текущий блок, впереди — пока путь однозначен. Развилка её
     * обрывает: у маршрута с двумя ветками покупки была бы видна и та, от которой отказались. Тупики срыва и возвраты
     * назад впереди не считаются. Блоки сравниваются по имени: у двух веток покупки блок «Согласуем с поставщиком» свой.
     *
     * $guess — менеджеру (04.10.2026, владелец: путь из одного шага ничего не говорит): на развилке путь идёт дальше
     * главной дорогой — двойник текущего блока (ветка с блоком того же имени) не в счёт, из остальных — раньше
     * стоящий в маршруте. Пройденное всё равно по журналу; CRM рисует путь «серым до развилки», без догадки.
     *
     * @return Collection<int, Block>
     */
    public static function ladder(Stage $stage, array $passedNames, ?Deal $deal = null, bool $guess = false): Collection
    {
        $all = ShowMemo::get(self::MAP.$stage->workflow_id, fn () => $stage->workflow->blocks()->with('stages.exits.to.block')->get());
        $current = $all->firstWhere('id', $stage->block_id);
        // Блоки впереди по маршруту — журнал их «пройденными» не делает: маршрут поменяли на ходу (Совкомбанк 10.10.2026:
        // сначала «Забрал», потом оплата), и вход в старый этап блока «Оплата» ставил его позади — путь кончался текущим.
        $ahead = self::forward($all, $current, $deal);
        $behind = collect($passedNames)->map(fn ($name) => $all->firstWhere('name', $name))->filter()
            // Позади — в порядке журнала: он смотан на откатах, а порядок блоков в маршруте у веток свой.
            ->reject(fn (Block $b) => $b->name === $current->name || in_array($b->id, $ahead, true))->unique('name')->values();
        $ladder = $behind->push($current);
        $seen = $ladder->pluck('id')->all();
        while (true) {
            // Возврат назад («Отказываюсь» → снова приём) — не развилка пути вперёд: блоки раньше текущего не считаются.
            // Блоки из `to.block` — копии без этапов: берём те же блоки из уже загруженного маршрута, иначе каждый шаг
            // лестницы догружал этапы, исходы и цели по одному.
            $next = $current->nextBlocks($deal)->map(fn (Block $b) => $all->firstWhere('id', $b->id) ?? $b)
                // Блок конца («Сделка закрыта») стоит в маршруте раньше веток, дописанных после него, — возвратом он не бывает.
                ->reject(fn (Block $b) => $b->isDeadEnd() || in_array($b->id, $seen, true) || ($b->position < $current->position && ! $b->isFinal()));
            if ($guess && $next->count() > 1) {
                $names = $ladder->pluck('name')->all();
                $next = $next->reject(fn (Block $b) => in_array($b->name, $names, true))->sortBy('position')->take(1);
            }
            if ($next->count() !== 1) {
                return $ladder;
            }
            $current = $next->first();
            // Закрыть с неоплаченным подбором нельзя (25.12.2026, `Billing\FeeGate`): «Оплата подбора» видна впереди заранее.
            if (FeeGate::ahead($deal) && $current->stages->contains(fn (Stage $s) => $s->offer_state === OfferState::Delivered)
                && ($fee = $all->first(fn (Block $b) => $b->stages->contains(fn (Stage $s) => $s->name === FeeGate::PAY_STAGE)))
                && ! $ladder->contains(fn (Block $b) => $b->name === $fee->name)) {
                $ladder->push($fee);
            }
            $seen[] = $current->id;
            $ladder->push($current);
        }
    }

    /**
     * Блоки строго впереди текущего, пока путь однозначный (главной дорогой на развилке — меньший номер): id. Только вперёд
     * по маршруту — возвраты назад («Я передумал» → приём) сюда не входят.
     *
     * @return list<int>
     */
    private static function forward(Collection $all, Block $current, ?Deal $deal): array
    {
        $ids = [];
        $seen = [$current->id];
        while (true) {
            $next = $current->nextBlocks($deal)->map(fn (Block $b) => $all->firstWhere('id', $b->id) ?? $b)
                ->reject(fn (Block $b) => $b->isDeadEnd() || in_array($b->id, $seen, true) || ($b->position < $current->position && ! $b->isFinal()));
            if ($next->isEmpty()) {
                return $ids;
            }
            $current = $next->sortBy('position')->first();
            $seen[] = $current->id;
            $ids[] = $current->id;
        }
    }
}

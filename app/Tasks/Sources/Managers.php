<?php

namespace App\Tasks\Sources;

use App\Offers\Deal;
use App\Offers\Parallels;
use App\Tasks\Draft;
use App\Tasks\Kind;

/**
 * Дела менеджеров (13.12.2026) — те же, что «Ждут вас» и «Ваш ход» (`Deal::MANAGER_TURN_SQL`, `Deal::managerTask`): у менеджера в
 * XCAR Tasks и в пилюле «Менеджеры» у нас. Просрочку менеджера на сотрудника не переводим: горит красным у него (владелец).
 */
final class Managers
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        $deals = Deal::with(['offer', 'offer.positions.stage.block', 'offer.positions.stage.exits.to', 'openRequirement.stage', 'garageCar', 'contract', 'buyer'])
            ->whereNotNull('buyer_id')->live()->whereRaw(Deal::MANAGER_TURN_SQL)
            ->when($offerIds !== null, fn ($q) => $q->whereIn('offer_id', $offerIds ?: [0]))->get();
        $out = [];
        foreach ($deals as $deal) {
            Parallels::dress($deal->loadMissing('shadowStage'));
            $task = $deal->managerTask();
            if (! $task || ! $deal->buyer || $deal->is_demo) {
                continue;
            }
            $req = $task['kind'] === 'ask' ? $deal->openRequirement : null;
            $out[] = new Draft(key: 'mgr:'.$deal->id.':'.($req ? 'req'.$req->id : $task['kind'].':'.substr(md5($task['title']), 0, 8)),
                kind: Kind::Manager, title: $task['title'], offerId: $deal->offer_id, dealId: $deal->id, vendorId: $deal->offer?->vendor_id,
                since: $req?->created_at ?? $deal->updated_at, users: [(int) $deal->buyer_id], due: $task['due'], ownDue: true,
                action: ['label' => 'Открыть сделку', 'href' => $deal->href()]);
        }

        return $out;
    }
}

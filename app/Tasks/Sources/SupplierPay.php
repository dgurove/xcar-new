<?php

namespace App\Tasks\Sources;

use App\Billing\WorkDays;
use App\Offers\Actions\RemindSupplierPay;
use App\Offers\SupplierInvoice;
use App\Tasks\Draft;
use App\Tasks\Kind;

/**
 * Срок оплаты поставщика вышел, а документа об оплате нет (22.12.2026, VW Polo 0328/046/01192/26) — задача сотруднику: спросить менеджера,
 * оплачен ли счёт, и поставщика, ждёт ли он ещё. Закрывается сама: менеджер ответил шагом, поставщик подтвердил оплату, новый счёт.
 */
final class SupplierPay
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        $out = [];
        foreach (RemindSupplierPay::open()->when($offerIds !== null, fn ($q) => $q->whereIn('offer_id', $offerIds ?: [0]))->get() as $r) {
            $until = SupplierInvoice::payUntil($r->deal);
            if (! SupplierInvoice::late($until)) {
                continue;
            }
            $out[] = new Draft(key: 'supplier-pay:'.$r->deal_id.':'.$until->format('Y-m-d'), kind: Kind::PayCheck,
                title: 'Срок счёта поставщика вышел '.$until->format('d.m').': оплачен ли он и ждёт ли поставщик',
                offerId: $r->offer_id, dealId: $r->deal_id, vendorId: $r->deal->offer?->vendor_id, stageId: $r->stage_id,
                since: $until, due: WorkDays::add($until->copy()->startOfDay(), 1)->setTime(19, 0), ownDue: true);
        }

        return $out;
    }
}

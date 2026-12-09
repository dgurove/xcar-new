<?php

namespace App\Offers;

enum OfferEventType: string
{
    case Created = 'created';
    case Updated = 'updated';
    case StateChanged = 'state_changed';
    case BidPlaced = 'bid_placed';
    case BidWithdrawn = 'bid_withdrawn';
    case BidAccepted = 'bid_accepted';
    case BidDeclined = 'bid_declined';
    case Interest = 'interest';
    case Note = 'note';
    case StageEntered = 'stage_entered';
    case StageReminded = 'stage_reminded';
    case StageOverdue = 'stage_overdue';
    case PlaceChanged = 'place_changed';
    case RequirementAnswered = 'requirement_answered';
    case RouteDropped = 'route_dropped';
    case Scheduled = 'scheduled';
    case PickupAssigned = 'pickup_assigned';
    case InsurerReplied = 'insurer_replied';
    case Garage = 'garage';
    case Gallery = 'gallery_window';
    case SupplierLetter = 'supplier_letter';
    case ExtraRequest = 'extra_request';
    case Estimate = 'estimate';
    case Auction = 'auction';
    case Proposal = 'proposal';
    case Requested = 'requested';
    case Counter = 'counter';
    case Reprice = 'reprice'; // переоценка закупочной: пришла, применена, отклонена (28.10.2026, `Offers\Reprice`)
    case SupplierDeclined = 'supplier_declined'; // поставщик отказал продавать — сделка закрыта по причине (28.10.2026)
    case Wave = 'wave'; // открылась следующая волна показа: кому и через сколько после выхода (07.11.2026, `NotifyViewers::due`)
    case Revived = 'revived'; // письмо поставщика (18.11.2026) или заявка на приём (09.12.2026) вернули машину из «Без подтверждений» в «Без продажной цены» (`ReviveClosed`)
    case Parallel = 'parallel'; // параллельная сделка: поручили, её шаг, взяли в работу, закрыли (07.11.2026, `Offers\Parallels`)
    case Freeze = 'freeze'; // заморозка доступа менеджера по сделке: поставили, сняли, оттаяла сама (01.12.2026, `Offers\Debts`)
}

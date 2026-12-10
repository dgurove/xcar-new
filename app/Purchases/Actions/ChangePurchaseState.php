<?php

namespace App\Purchases\Actions;

use App\Live\Publisher;
use App\Live\Topics;
use App\Notifications\PurchaseOpenedNotice;
use App\Purchases\Purchase;
use App\Purchases\PurchaseState;
use App\Support\Nav;
use App\Users\Role;
use App\Users\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final class ChangePurchaseState
{
    public function __invoke(Purchase $purchase, PurchaseState $next, User $by): Purchase
    {
        $allowed = match ($purchase->state) {
            PurchaseState::Draft => [PurchaseState::Open, PurchaseState::Archived],
            PurchaseState::Open => [PurchaseState::Draft, PurchaseState::Archived],
            PurchaseState::Archived => [PurchaseState::Draft],
        };
        if (! in_array($next, $allowed, true)) {
            throw ValidationException::withMessages(['state' => "Из «{$purchase->state->label()}» нельзя в «{$next->label()}»"]);
        }
        if ($next === PurchaseState::Open && ! $purchase->cars()->exists()) {
            throw ValidationException::withMessages(['state' => 'В закупке нет ТС']);
        }
        $wasPublic = $purchase->state->isPublic();
        $purchase->update(['state' => $next]);
        // Вкладка «Закупка» менеджеров встаёт и уходит с состоянием закупки — их числа сайта заново.
        Nav::forgetSiteCounts();
        if ($next === PurchaseState::Open && ! $wasPublic) {
            // Только тем, кому в ней что-то видно (запреты по типам ТС), без демо-кабинетов.
            $to = User::withRole(Role::Manager)->where('is_demo', false)->get()->filter(fn (User $u) => $u->canSeePurchases() && Purchase::siteNumbers($u));
            Notification::send($to, new PurchaseOpenedNotice($purchase));
        }
        app(Publisher::class)->refresh(Topics::CATALOG, ['/purchases', "/purchases/{$purchase->number}"]);

        return $purchase;
    }
}

<?php

namespace App\Billing\Console;

use App\Billing\InvoiceState;
use App\Billing\Payment;
use App\Billing\PaymentState;
use App\Support\Money;
use App\Support\Nav;
use Illuminate\Console\Command;

/**
 * Разово: заявки «Оплатил» по счетам, уже оплаченным другими оплатами (05.12.2026, Haval Jolion: заявка на 760 000 ₽ висела в
 * «Оплатах» и в значке после того, как счёт закрыли наличными и банком). Дальше их гасит сама `RecordPayment`. Без `--apply` — список.
 */
final class ClosePaidClaims extends Command
{
    protected $signature = 'billing:close-paid-claims {--apply}';

    protected $description = 'Погасить заявки об оплате по оплаченным счетам';

    public function handle(): int
    {
        $claims = Payment::where('state', PaymentState::Claimed)->whereNull('voided_at')
            ->whereHas('invoice', fn ($q) => $q->withoutGlobalScopes()->where('state', InvoiceState::Paid))
            ->with(['invoice' => fn ($q) => $q->withoutGlobalScopes()->with('deal.offer')])->get();
        foreach ($claims as $p) {
            $this->line($p->id.': '.Money::rub($p->amount).' от '.$p->created_at->format('d.m').', счёт '.$p->invoice->id.' оплачен '.$p->invoice->paid_at?->format('d.m')
                .($p->invoice->deal?->offer ? ', '.$p->invoice->deal->offer->title() : ''));
        }
        if (! $this->option('apply')) {
            $this->info($claims->count().' — без --apply ничего не меняю');

            return self::SUCCESS;
        }
        Payment::whereKey($claims->pluck('id'))->update(['voided_at' => now(), 'reject_reason' => 'Счёт оплачен', 'decided_at' => now()]);
        Nav::forgetStaffCounts();
        $this->info('Погашено: '.$claims->count());

        return self::SUCCESS;
    }
}

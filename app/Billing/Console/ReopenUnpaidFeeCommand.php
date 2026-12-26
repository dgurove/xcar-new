<?php

namespace App\Billing\Console;

use App\Billing\Actions\ReturnForFee;
use App\Billing\FeeState;
use App\Offers\Deal;
use App\Users\Role;
use App\Users\User;
use Illuminate\Console\Command;

/** Закрытые сделки с неоплаченным подбором (25.12.2026, `ReturnForFee`): без `--apply` — список, с ним — вернуть названные в `--only`. */
class ReopenUnpaidFeeCommand extends Command
{
    protected $signature = 'deals:reopen-unpaid-fee {--only= : id сделок через запятую} {--apply}';

    protected $description = 'Закрытые с неоплаченным подбором: показать или вернуть на «Оплату подбора»';

    public function handle(ReturnForFee $return): int
    {
        $only = array_filter(array_map('intval', explode(',', (string) $this->option('only'))));
        if ($this->option('apply') && ! $only) {
            $this->error('С --apply нужны номера в --only');

            return self::FAILURE;
        }
        $deals = Deal::with(['offer', 'buyer'])->whereNotNull('closed_at')->whereNull('cancelled_at')->where('parallel', false)
            ->when($only, fn ($q) => $q->whereIn('id', $only), fn ($q) => $q->whereIn('fee_state', FeeState::OWED))->orderBy('id')->get();
        $by = $this->option('apply') ? User::withRole(Role::Admin)->orderBy('id')->firstOrFail() : null;

        foreach ($deals as $deal) {
            $line = "{$deal->id} № {$deal->offer?->number} {$deal->offer?->title()}, {$deal->buyer?->name}: {$deal->fee_state}";
            $why = ReturnForFee::refuses($deal);
            if ($why || ! $by) {
                $this->line($line.', '.($why ?? 'можно вернуть'));

                continue;
            }
            $deal = $return($deal, $by);
            $this->line($line.', на «'.$deal->offer->fresh()->stage()?->name.'», ход '.($deal->offer->fresh()->position()?->waitsFor()->value));
        }

        return self::SUCCESS;
    }
}

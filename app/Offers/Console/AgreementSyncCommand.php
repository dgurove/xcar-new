<?php

namespace App\Offers\Console;

use App\Billing\FeeState;
use App\Offers\Deal;
use App\Offers\OfferState;
use App\Workflow\Track;
use Illuminate\Console\Command;

/**
 * Сверка «поставщик согласовал» (`deals.agreed_at`) с шагом сделки (11.12.2026): у Альфы и Энергогаранта «Подтверждение покупки»
 * стало шагом согласования (`Stage::isAgreement`), а сделки на нём уже числились согласованными с «Беру в работу». Идущей сделке,
 * что стоит на шаге согласования, отметку снять; стоит дальше, а отметки нет, — показать (ставит её вход в шаг, `AgreeDeal`).
 * Что менеджеру уже отправили до согласия, — показать, не трогать. Без `--apply` — только показать.
 */
class AgreementSyncCommand extends Command
{
    protected $signature = 'deals:agreement-sync {--apply : снять отметку, а не только показать}';

    protected $description = 'Отметка «поставщик согласовал» по шагу сделки: на шаге согласования — снять';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $reset = 0;
        $deals = Deal::active()->where('parallel', false)->with(['offer.vendor', 'offer.positions.stage.exits', 'buyer', 'contract'])->orderBy('id')->get();
        foreach ($deals as $deal) {
            if ($deal->isCommission() || ! ($stage = $deal->offer?->position(Track::Sale)?->stage)) {
                continue;
            }
            $where = sprintf('№%s %s, %s, «%s»', $deal->offer->number, $deal->offer->vendor?->name, $deal->buyer?->name ?? 'без менеджера', $stage->name);
            if ($stage->isAgreement() && $deal->agreed_at) {
                $sent = $deal->invoices()->where('direction', 'issued')->whereNotNull('shown_at')->get()
                    ->map(fn ($i) => $i->label().' отправлен '.$i->shown_at->format('d.m'))
                    ->when($deal->contract?->shown_at, fn ($c) => $c->push('договор отправлен '.$deal->contract->shown_at->format('d.m')));
                $this->line($where.': снять «согласовано» '.$deal->agreed_at->format('d.m').($sent->isEmpty() ? '' : '; уже у менеджера: '.$sent->implode(', ')));
                if ($apply) {
                    $deal->forceFill(['agreed_at' => null])->save();
                    FeeState::sync($deal->fresh());
                }
                $reset++;
            } elseif (! $stage->isAgreement() && ! $deal->agreed_at && in_array($stage->offer_state, [null, OfferState::Sold], true)) {
                $this->line($where.': дальше согласования, а отметки нет');
            }
        }
        $this->info(($apply ? 'Снято: ' : 'Снять: ').$reset);

        return self::SUCCESS;
    }
}

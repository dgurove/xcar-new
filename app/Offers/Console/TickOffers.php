<?php

namespace App\Offers\Console;

use App\Billing\Jobs\ReadCard;
use App\Billing\Jobs\ReadPassport;
use App\Live\Publisher;
use App\Live\Topics;
use App\Mail\Scan\AutoScan;
use App\Notifications\Batch;
use App\Offers\Actions\AutoOffer;
use App\Offers\Actions\BindingAlarm;
use App\Offers\Actions\FirstLook;
use App\Offers\Actions\LapseRefused;
use App\Offers\Actions\NotifyBidsClosed;
use App\Offers\Actions\NotifyNewOffers;
use App\Offers\Actions\NotifyViewers;
use App\Offers\Actions\PublishDueSlots;
use App\Offers\Actions\RemindCounter;
use App\Offers\Actions\RemindEstimates;
use App\Offers\Actions\RemindExclusiveEnding;
use App\Offers\Actions\RemindUnreadClosing;
use App\Offers\Actions\ReturnClosedToRated;
use App\Offers\Actions\SendToAuction;
use App\Offers\Actions\ShowInGallery;
use App\Offers\Bid;
use App\Offers\BidState;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\PlannedLetters;
use App\Offers\TakeApprovals;
use App\Support\HoldsSingleRun;
use App\Workflow\Actions\RemindAsks;
use App\Workflow\Actions\RemindStalled;
use App\Workflow\Actions\TickStages;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class TickOffers extends Command
{
    use HoldsSingleRun;

    protected $signature = 'offers:tick';

    protected $description = 'Часы предложений: слот 16:00, черновики в галерею, исходы по времени, просрочки, напоминания, «приём закрыт» владельцу, следующие волны показа, новые предложения пачкой после 5 минут тишины, напоминания об оценке, на аукцион без подтверждений, черновики из писем, мягкие напоминания менеджеру о шагах без срока, «Напомнить через…» менеджера, после отказа менеджера никто не подтвердил — в архив и «не актуально», паника по сроку обязывающего предложения, за 3 часа до конца приёма — об избранном, непросмотренных и открытых без подтверждений, за 30 минут — об избранном, приём закрыт без подтверждений — в «Оцененные», эксклюзив оценившего кончился без подтверждения — всем';

    public function handle(PublishDueSlots $slots, TickStages $tick, NotifyBidsClosed $closed, NotifyViewers $waves, NotifyNewOffers $digest, ShowInGallery $gallery, RemindEstimates $estimates, AutoOffer $auto, SendToAuction $auction, RemindStalled $stalled, BindingAlarm $binding, RemindUnreadClosing $unread, ReturnClosedToRated $rated, FirstLook $firstLook, RemindAsks $remind, LapseRefused $lapse, RemindCounter $counterRemind, RemindExclusiveEnding $exclusiveEnding): int
    {
        return $this->holdingSingleRun('offers:tick', function () use ($slots, $tick, $closed, $waves, $digest, $gallery, $estimates, $auto, $auction, $stalled, $binding, $unread, $rated, $firstLook, $remind, $lapse, $counterRemind, $exclusiveEnding) {
            // Утренней сводки «Горит» с 13.12.2026 нет (владелец: «о деле говорит задача»): просроченное — красным в задачах и
            // одним пушем в срок (`App\Tasks\Actions\TickTasks` ниже).
            // Слот — первым: выпущенные им предложения тем же тиком уходят менеджерам одним уведомлением (волны).
            // Первый взгляд кончился — до «приём закрыт»: не подтвердили — открывается всем с новым сроком, без «приём закрыт».
            $counts = ['slot' => $slots(), 'gallery' => $gallery->due(), 'first_look' => $firstLook->due()] + $tick() + ['closing' => $closed->closing(), 'closed' => $closed(), 'auction' => $auction->due(), 'lapse' => $lapse->due(), 'rated' => $rated(), 'waves' => $waves->due(), 'digest' => $digest(), 'unread' => $unread(), 'favorites' => $unread->last(), 'estimates' => $estimates->due(), 'stalled' => $stalled(), 'binding' => $binding(), 'remind' => $remind(), 'counter_remind' => $counterRemind(), 'exclusive_ending' => $exclusiveEnding()]
                // Письмо-предложение не завелось черновиком при приходе (выкладка); документы черновиков из писем дочитать —
                // раз в пять минут, как у парковки: проход читает письма всех их веток.
                + ['drafts' => $auto->catchUp(), 'read' => now()->minute % 5 === 0 ? AutoScan::sweep(offers: true) : 0]
                + ['expired' => $this->expired(), 'passports' => ReadPassport::retryStuck(), 'cards' => ReadCard::retryStuck()]
                // Запланированные письма поставщику: потерянное — отправить, ненужное — снять (`PlannedLetters::sweep`).
                + ['planned' => app(PlannedLetters::class)->sweep()]
                // «Беру в работу» за менеджера ждёт согласования админа: каждые 15 минут — снова, ненужные — снять (`TakeApprovals::sweep`).
                + ['approvals' => TakeApprovals::sweep()]
                // Срок оплаты у поставщика подходит (`RemindSupplierPay`, 22.12.2026) — раз в пять минут: читает письма со счётом.
                + ['supplier_pay' => now()->minute % 5 === 0 ? rescue(fn () => count(app(\App\Offers\Actions\RemindSupplierPay::class)()), 0, report: true) : 0]
                // Вопрос поставщика у менеджера дольше четырёх рабочих часов — снова сотруднику (`ReplyReview::sweep`, 27.12.2026).
                // Новая цена сделки, что стала не нужна: заплатили, подписали, отменили (`TalkPrice::sweep`, 28.12.2026).
                + ['price_talks' => rescue(fn () => \App\Offers\Actions\TalkPrice::sweep(), 0, report: true)]
                + ['asked' => rescue(fn () => \App\Offers\ReplyReview::sweep(), 0, report: true)]
                // Срок задачи вышел — один пуш исполнителям (`App\Tasks\Actions\TickTasks`, 13.12.2026).
                + ['tasks' => rescue(fn () => app(\App\Tasks\Actions\TickTasks::class)(), 0, report: true)]
                // Письма без ТС, которые никто не разобрал, — владельцу каждый час (`Mail\Actions\UnhandledAlarm`, 30.12.2026).
                + ['unhandled_mail' => rescue(fn () => app(\App\Mail\Actions\UnhandledAlarm::class)(), 0, report: true)]
                // Массовое сотрудникам — пачкой (`Notifications\Batch`): созревшие уходят одним уведомлением.
                + ['batches' => Batch::flush()];
            $this->line(collect($counts)->filter()->map(fn ($n, $k) => "{$k}: {$n}")->implode(', ') ?: 'тихо');

            return self::SUCCESS;
        });
    }

    /**
     * Срок приёма прошёл — строка переезжает из «Опубликованных» в «Приём закрыт» (или в «Есть подтверждения» — порядок):
     * это не правка записи, события не было, и строка висела в «Опубликованных» до перезагрузки (18.10.2026). Номера,
     * у которых срок прошёл с прошлого тика, — строкой в открытые списки CRM.
     */
    private function expired(): int
    {
        // В кэше — число, не дата: объекты кэш не принимает (`serializable_classes` выключен), Carbon возвращался обломком.
        $now = now();
        $since = Carbon::createFromTimestamp((int) Cache::get('offers:expired-tick', $now->copy()->subMinutes(5)->getTimestamp()), $now->getTimezone());
        $closed = Offer::where('state', OfferState::Open)->whereBetween('bids_close_at', [$since, $now])->get(['id', 'number']);
        $numbers = $closed->pluck('number')->filter()->all();
        Cache::put('offers:expired-tick', $now->getTimestamp(), now()->addDay());
        if ($numbers) {
            app(Publisher::class)->rows(Topics::STAFF, ['/offers' => $numbers]);
        }
        // Подтвердившим машина переходит из «Предложений» в «Сделки → Ждут решения» (02.11.2026) — и резерву, когда машину уже
        // отдали другому (продана до срока, `Offer::siteList` держит её у него до срока).
        $reserve = Offer::where('state', OfferState::Sold)->whereBetween('bids_close_at', [$since, $now])->pluck('id');
        Bid::whereIn('offer_id', $closed->pluck('id')->merge($reserve))->where('state', BidState::Active)->distinct()->pluck('user_id')
            ->each(fn ($id) => app(Publisher::class)->refreshSoon(Topics::user($id), ['/deals', '/offers']));

        return count($numbers);
    }
}

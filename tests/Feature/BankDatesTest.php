<?php

namespace Tests\Feature;

use App\Billing\Bank\Actions\ApplyRefund;
use App\Billing\Bank\Actions\LinkTransaction;
use App\Billing\Bank\Actions\MatchTransaction;
use App\Billing\Bank\Actions\SortUnmatched;
use App\Billing\Bank\CarMatch;
use App\Billing\Bank\Transaction;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\MoneyIn;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Выписка Сбера → «Продано» и «Оплачено» (14.11.2026, владелец: «почему нигде не проставлены даты — связь со СберБизнесом же
 * есть»): поступление с VIN — первая дата продажи, платёж Совкомбанку «по договору комиссии № …» — «Оплачено». Ошибка
 * молчалива: даты просто не встанут, как не вставали.
 */
class BankDatesTest extends TestCase
{
    use RefreshDatabase;

    private function deal(?\Closure $before = null): Deal
    {
        Storage::fake('private');
        Notification::fake();
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '238163/2026', 'vin' => 'XTA21140064123456', 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $before && $before();
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());

        return app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1200000), $admin, 50000, scheme: DealScheme::Prime)->fresh();
    }

    private function tx(string $dir, string $day, string $purpose, ?string $inn = null): Transaction
    {
        return Transaction::create(['external_id' => uniqid(), 'account' => '1', 'booked_at' => $day, 'direction' => $dir, 'amount' => 100000,
            'counterparty' => 'Кто-то', 'counterparty_inn' => $inn, 'purpose' => $purpose, 'state' => $dir === 'in' ? Transaction::UNMATCHED : Transaction::OUTGOING]);
    }

    public function test_bank_rows_set_sold_and_paid(): void
    {
        // Выписка — про сделку с месяца до неё (`StampDealMoney::since`): даты строк ниже — ноябрь, сделка — тогда же.
        $this->travelTo('2026-11-12 12:00');
        $deal = $this->deal();
        $link = app(LinkTransaction::class);
        $link($this->tx('in', '2026-11-10', 'Оплата TC LADA 2014 г.в. vin: XTA21140064123456. НДС не облагается'));
        $link($this->tx('in', '2026-11-05', 'Аванс за ТС vin XTA21140064123456'));
        $this->assertSame('2026-11-05', $deal->fresh()->paid_in_at?->toDateString(), 'первый платёж');
        // «Не наше» — не продажа (17.11.2026): более ранняя строка с той же машиной, отмеченная «Не наше», дату не двигает.
        $foreign = $this->tx('in', '2026-11-01', 'Оплата ТС vin XTA21140064123456');
        $foreign->forceFill(['state' => Transaction::IGNORED, 'note' => 'Не наше'])->save();
        $link($foreign);
        $this->assertSame('2026-11-05', $deal->fresh()->paid_in_at?->toDateString(), '«Не наше» не считается');

        $out = $link($this->tx('out', '2026-11-12', 'Оплата за поврежденный автомобиль LADA, р/н У757РУ152, по договору комиссии № 238163/2026. НДС не облагается', '7812016906'));
        $this->assertTrue($out?->is($deal));
        $this->assertSame('2026-11-12', $deal->fresh()->supplier_paid_at?->toDateString());
    }

    public function test_two_cars_are_not_guessed(): void
    {
        $this->deal();
        Offer::create(['claim_ref' => '777777/2026', 'vin' => 'XTA21140064999999'])->forceFill(['state' => OfferState::Draft])->save();
        $this->assertNull(CarMatch::of('vin XTA21140064123456 и XTA21140064999999'));
        $this->assertSame('claim', CarMatch::of('по договору комиссии № 238163/2026')['by'] ?? null);
        $this->assertSame('claim', CarMatch::of('по договору комиссии № 238163 /2026. НДС не облагается')['by'] ?? null, 'пробел у дроби');
    }

    /** Возврат покупателю из выписки (29.12.2026, 591387/2026): возвращённое зачлось в новую сделку ТС и держало её оплаченной. */
    public function test_money_given_back_never_pays_the_next_deal(): void
    {
        $this->travelTo('2026-11-25 12:00');
        $in = null;
        $deal = $this->deal(function () use (&$in) {
            $in = $this->payer('КИНДЕЕВ ЛЕОНИД ЮРЬЕВИЧ', $this->tx('in', '2026-11-16', 'Оплата ТС vin XTA21140064123456', '744843515206'), 1437000);
            app(SortUnmatched::class)($in);
            foreach ([1000000, 437000] as $sum) {
                $out = $this->payer('КИНДЕЕВ ЛЕОНИД ЮРЬЕВИЧ', $this->tx('out', '2026-11-19', 'Возврат денежных средств за ТС VIN: XTA21140064123456', '744843515206'), $sum);
                $this->assertTrue(app(ApplyRefund::class)($out)?->is($in));
            }
        });
        app(SortUnmatched::class)->retry($in->fresh());
        app(MatchTransaction::class)($in->fresh());

        $this->assertSame(Transaction::REFUNDED, $in->fresh()->note);
        $this->assertEquals(0, $deal->credited());
        app(LinkTransaction::class)($in->fresh());
        $this->assertEquals(0, MoneyIn::received($deal));
        $this->assertNull($deal->fresh()->paid_in_at);
    }

    public function test_refund_takes_the_credit_back(): void
    {
        $this->travelTo('2026-11-25 12:00');
        $deal = $this->deal();
        // Физлицо через Сбер: счёт у него банковский, узнаём по ФИО.
        $in = $this->payer('ПАО Сбербанк//ИЛЮХИН ВЛАДИМИР ИВАНОВИЧ//3600744969159//', $this->tx('in', '2026-11-20', 'ТС vin XTA21140064123456', '7707083893'), 1000000);
        app(MatchTransaction::class)($in);
        app(LinkTransaction::class)($in->fresh());
        $this->assertEquals(1000000, $deal->credited());
        $back = fn (string $who, int $sum, string $why = 'Возврат денежных средств за ТС VIN XTA21140064123456') => app(ApplyRefund::class)($this->payer($who, $this->tx('out', '2026-11-24', $why), $sum));

        // Другой получатель, не возврат, больше пришедшего — не трогаем.
        $this->assertNull($back('ПЕТРОВ ПЁТР ПЕТРОВИЧ', 1000000));
        $this->assertNull($back('ИЛЮХИН ВЛАДИМИР ИВАНОВИЧ', 1000000, 'Оплата услуг, ТС vin XTA21140064123456'));
        $this->assertNull($back('ИЛЮХИН ВЛАДИМИР ИВАНОВИЧ', 1000001));
        $this->assertEquals(1000000, $deal->credited());

        $this->assertNotNull($back('ИЛЮХИН ВЛАДИМИР ИВАНОВИЧ', 400000));
        $this->assertEquals([600000, 600000, Transaction::MATCHED], [$deal->credited(), MoneyIn::received($deal), $in->fresh()->state]);
        $this->assertSame('2026-11-20', $deal->fresh()->paid_in_at?->toDateString());

        // Остаток двумя платежами одного дня — разом, без лишнего счёта на промежуточный остаток.
        $invoices = \App\Billing\Invoice::count();
        $this->payer('ИЛЮХИН ВЛАДИМИР ИВАНОВИЧ', $this->tx('out', '2026-11-24', 'Возврат денежных средств за ТС VIN XTA21140064123456'), 500000);
        $this->assertNotNull($back('ИЛЮХИН ВЛАДИМИР ИВАНОВИЧ', 100000));
        $this->assertSame($invoices, \App\Billing\Invoice::count());
        $this->assertEquals([0, 0, 'Вернули'], [$deal->credited(), MoneyIn::received($deal), $in->fresh()->stateLabel()]);
        $this->assertNull($deal->fresh()->paid_in_at);
        $this->assertSame(0, \App\Billing\Invoice::where('credit_deal_id', $deal->id)->where('state', '!=', \App\Billing\InvoiceState::Void)->count());
        $this->assertSame(0, \App\Billing\Receipts\Receipt::count());
    }

    private function payer(string $who, Transaction $tx, int $sum): Transaction
    {
        $tx->update(['counterparty' => $who, 'amount' => $sum]);

        return $tx->fresh();
    }
}

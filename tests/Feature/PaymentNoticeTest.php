<?php

namespace Tests\Feature;

use App\Billing\Actions\ClaimPayment;
use App\Billing\Actions\ConfirmPayment;
use App\Billing\Actions\IssueInvoice;
use App\Billing\Actions\RecordPayment;
use App\Billing\Actions\RejectPayment;
use App\Billing\Bank\Actions\MatchTransaction;
use App\Billing\Bank\Transaction;
use App\Billing\ChargeKind;
use App\Billing\Invoice;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PaymentSource;
use App\Notifications\DealEventNotice;
use App\Notifications\PaymentLines;
use App\Notifications\TelegramChannel;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Уведомление об оплате говорит, кто кому заплатил, за что и как (22.12.2026, владелец по «Оплата принята 550 000 ₽ / Howo / XCAR»:
 * «кто кому заплатил вообще непонятно»). Перепутать плательщика — молчаливо и дорого: сотрудник решит, что деньги от другого.
 */
class PaymentNoticeTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;

    private User $andrey;

    private User $manager;

    private Deal $deal;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['xcar.mercure.hub' => '']);
        $this->boss = User::create(['name' => 'Дмитрий Гуров', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->andrey = User::create(['name' => 'Андрей Кузнецов', 'phone' => '79000000003', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Роман Корабельников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $offer = Offer::create(['vendor_id' => Vendor::firstOrCreate(['name' => 'Совкомбанк Страхование'])->id, 'claim_ref' => '702703/2026', 'floor_price' => 500000, 'asking_price' => 550000]);
        $this->deal = Deal::create(['offer_id' => $offer->id, 'buyer_id' => $this->manager->id, 'amount' => 550000]);
        $this->invoice = $this->bill(PartyKind::Entrepreneur, 'КАНАТАЕВ ИЛЬЯ АЛЕКСАНДРОВИЧ', '771234567890', ChargeKind::Sale, 550000);
        Notification::fake();
    }

    private function bill(PartyKind $kind, string $name, ?string $inn, ChargeKind $for, int $sum): Invoice
    {
        $invoice = app(IssueInvoice::class)(Party::create(['kind' => $kind, 'name' => $name, 'inn' => $inn]), $this->boss, 'issued', $for, now()->addDays(3),
            lines: [['title' => 'Оплата', 'price' => $sum]]);
        $invoice->update(['deal_id' => $this->deal->id]);

        return $invoice->fresh();
    }

    private function transfer(int $sum, string $from, ?string $inn): Transaction
    {
        return Transaction::create(['external_id' => uniqid(), 'account' => '40702810340000004750', 'booked_at' => now(), 'direction' => 'in', 'amount' => $sum, 'counterparty' => $from, 'counterparty_inn' => $inn,
            'purpose' => 'Оплата', 'doc_number' => '15', 'state' => Transaction::UNMATCHED]);
    }

    /** Последнее уведомление об оплате Дмитрию — заголовок и строки Telegram, как он их видит. */
    private function seen(): array
    {
        $n = Notification::sent($this->boss, DealEventNotice::class)->last();
        $m = TelegramChannel::shape($n->toTelegram(), $n, $this->boss);
        $text = str_replace("\u{00A0}", ' ', $m['title']."\n".implode("\n", array_map(fn ($l) => strip_tags((string) $l), $m['lines'])));
        $this->assertStringNotContainsString('XCAR', $text);

        return explode("\n", $text);
    }

    public function test_bank_transfer_names_payer_receiver_form_and_manager(): void
    {
        User::where('system', true)->exists() || tap(new User(['name' => 'XCAR', 'approved_at' => now()]))->forceFill(['system' => true])->save();
        app(MatchTransaction::class)($this->transfer(550000, 'КАНАТАЕВ ИЛЬЯ АЛЕКСАНДРОВИЧ (ИП)', '771234567890'));

        $seen = $this->seen();
        $this->assertSame('Пришла оплата за ТС 550 000 ₽', $seen[0]);
        $this->assertContains('ИП Канатаев Илья Александрович → ПРАЙМ', $seen);
        $this->assertContains('Переводом на расчётный счёт, автоматически по выписке', $seen);
        $this->assertContains('Счёт '.$this->invoice->label().' оплачен полностью', $seen);
        $this->assertContains('Менеджер Роман Корабельников', $seen);
        $this->assertSame('702703/2026', end($seen));
    }

    public function test_someone_else_paid_partly_and_staff_linked_it(): void
    {
        app(MatchTransaction::class)($this->transfer(200000, 'ОБЩЕСТВО С ОГРАНИЧЕННОЙ ОТВЕТСТВЕННОСТЬЮ "СКУ-ЛЕКС"', '7700000001'), $this->invoice, $this->andrey);

        $seen = $this->seen();
        $this->assertContains('ООО «СКУ-ЛЕКС» → ПРАЙМ', $seen);
        $this->assertContains('Покупатель ИП Канатаев Илья Александрович', $seen);
        $this->assertContains('Переводом на расчётный счёт, по выписке', $seen);
        $this->assertContains('Счёт '.$this->invoice->label().', остаток 350 000 ₽', $seen);
        $this->assertContains('Сотрудник Андрей Кузнецов', $seen);
    }

    public function test_bank_as_middleman_is_not_a_payer(): void
    {
        app(MatchTransaction::class)($this->transfer(550000, 'Московский банк Сбербанка России', '7707083893'), $this->invoice, $this->andrey);

        $this->assertContains('Покупатель ИП Канатаев Илья Александрович → ПРАЙМ', $this->seen());
    }

    public function test_cash_for_selection_and_rejected_claim(): void
    {
        $fee = $this->bill(PartyKind::Person, 'Бородин Вячеслав Дмитриевич', null, ChargeKind::Selection, 117000);
        $claim = app(ClaimPayment::class)($fee, $this->manager, 117000, now(), source: PaymentSource::Cash);
        app(ConfirmPayment::class)($claim, $this->andrey);

        $seen = $this->seen();
        $this->assertSame('Пришла оплата за подбор 117 000 ₽', $seen[0]);
        $this->assertContains('Покупатель Бородин Вячеслав Дмитриевич → ПРАЙМ', $seen);
        $this->assertContains('Наличными, оплачено полностью', $seen);

        $claim = app(ClaimPayment::class)($this->invoice, $this->manager, 550000, now(), source: PaymentSource::Cash);
        app(RejectPayment::class)($claim, $this->andrey, 'Денег в кассе нет');
        $seen = $this->seen();
        $this->assertSame('Оплата за ТС 550 000 ₽ не поступила', $seen[0]);
        $this->assertContains('Денег в кассе нет', $seen);
        $this->assertStringNotContainsString('→', implode(' ', $seen));
    }

    /** Зачёт: деньги пришли по другому счёту — платил тот, на кого он; это сам менеджер — одной строкой. */
    public function test_credit_names_who_really_paid(): void
    {
        $other = $this->bill(PartyKind::Person, 'Корабельников Роман Аркадьевич', null, ChargeKind::Service, 550000);
        $payment = app(RecordPayment::class)($this->invoice, $this->boss, 550000, source: PaymentSource::Credit);
        $payment->update(['credit_invoice_id' => $other->id]);

        $lines = PaymentLines::received($payment->fresh(['invoice.party', 'invoice.deal.buyer']));
        $this->assertSame('Менеджер Роман Корабельников → ПРАЙМ', $lines[0]);
        $this->assertContains('Покупатель ИП Канатаев Илья Александрович', $lines);
        $this->assertContains('Зачётом по счёту '.$other->label(), $lines);
        $this->assertCount(1, array_filter($lines, fn ($l) => str_contains($l, 'Роман Корабельников')));
    }
}

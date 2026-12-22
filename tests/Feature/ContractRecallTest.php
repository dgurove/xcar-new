<?php

namespace Tests\Feature;

use App\Billing\Invoice;
use App\Billing\Party;
use App\Notifications\DocRecalledNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\EditContract;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Actions\ShowToManager;
use App\Offers\ContractEdit;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Dkp\Contract;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * «Отозвать» счёт и договор и исправленный договор (19.11.2026, владелец: «ОЧЕНЬ не хватает возможности отозвать счёт и договор»,
 * «скачать docx, отредактировать и отправить менеджеру его»). Ошибки молчаливые и дорогие: менеджер платит по отозванному счёту,
 * получает не тот договор или отзыв ломает оплаченный счёт.
 */
class ContractRecallTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private string $crm;

    private function deal(): Deal
    {
        Storage::fake('private');
        $this->crm = 'http://'.config('xcar.crm_host');
        Notification::fake();
        $this->app['db']->extend('pgsql_async', fn () => $this->app['db']->connection('pgsql'));
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Армен Хачян', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        // НДС поставщика 5 % — как ставка ПРАЙМ: счёт за ТС одной строкой с подбором (20.11.2026, `Deal::splitsSelection`).
        $offer = Offer::create(['vendor_id' => $vendor->id, 'supplier_vat' => 5, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->car->update(['vin' => 'LVTDB21B8RE049131', 'year' => 2024, 'pts' => '164302109662152', 'color' => 'Белый']);
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1050000), $this->admin, 30000, scheme: DealScheme::Prime);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => '+7 900 555-44-33'], 'buyer' => ['kind' => 'person',
            'name' => 'Файзулаев Комил', 'birth_at' => '1985-05-05', 'passport' => '11 11 111111', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-10-10', 'reg_address' => 'г. Москва']], $this->manager);
        $this->passportFor($deal->fresh()->contract->buyer);
        // Собственник по договору комиссии — Совкомбанк: без него договор ПРАЙМ не готов.
        $owner = Party::create(['kind' => 'company', 'name' => 'ПАО «Совкомбанк»', 'inn' => '4401116480']);
        DealContract::for($deal->fresh())->update(['seller_party_id' => $owner->id]);

        return $deal->fresh();
    }

    public function test_invoice_recall_hides_it_keeps_number_and_refuses_after_payment(): void
    {
        $deal = $this->deal();
        $invoice = $deal->issuedInvoices()->where('state', '!=', 'void')->sole();
        app(ShowToManager::class)->invoice($deal, $invoice, $this->admin);
        $number = $invoice->fresh()->number;
        $this->assertTrue($invoice->fresh()->isVisibleToManager($this->manager));
        $this->assertTrue(ShowToManager::canRecallInvoice($invoice->fresh()));

        // В строке счёта CRM — «Отозвать» вместо «Отправить».
        $this->actingAs($this->admin);
        $this->post($this->crm.'/work/deals/'.$deal->id.'/invoices/'.$invoice->id.'/recall')->assertRedirect();
        $recalled = $invoice->fresh();
        $this->assertNull($recalled->shown_at);
        $this->assertSame($number, $recalled->number);
        $this->assertFalse($recalled->isVisibleToManager($this->manager));
        $this->assertSame(0, Invoice::visibleToManager($this->manager)->count());
        Notification::assertSentTo($this->manager, DocRecalledNotice::class);

        // Отправили снова — тот же номер.
        app(ShowToManager::class)->invoice($deal->fresh(), $recalled, $this->admin);
        $this->assertSame($number, $invoice->fresh()->number);
        $this->assertTrue($invoice->fresh()->isVisibleToManager($this->manager));

        // Деньги пришли — отозвать нельзя.
        $invoice->fresh()->payments()->create(['party_id' => $invoice->party_id, 'amount' => 1000, 'paid_at' => now(), 'source' => 'bank', 'state' => 'confirmed', 'created_by' => $this->admin->id]);
        $invoice->fresh()->forceFill(['paid' => 1000])->save();
        $this->assertFalse(ShowToManager::canRecallInvoice($invoice->fresh()));
        $this->expectException(ValidationException::class);
        app(ShowToManager::class)->recallInvoice($deal->fresh(), $invoice->fresh(), $this->admin);
    }

    public function test_contract_recall_and_edited_contract_goes_to_manager(): void
    {
        $deal = $this->deal();
        $contract = DealContract::for($deal);
        $this->assertSame([], $contract->missing(), 'договор теста должен быть готов');
        $this->actingAs($this->admin);

        // Исправленный PDF-ом: менеджеру уйдёт он, Word у него нет; номер договора выдан при правке и не меняется отправкой.
        $this->assertTrue(EditContract::allows($deal));
        $this->post($this->crm.'/work/deals/'.$deal->id.'/contract/edited', ['file' => UploadedFile::fake()->createWithContent('dogovor.pdf', '%PDF-1.4 исправленный')])->assertRedirect();
        $deal = $deal->fresh();
        $this->assertTrue(ContractEdit::has($deal));
        $this->assertFalse(ContractEdit::hasWord($deal));
        $this->assertFalse(ContractEdit::stale($deal));
        $code = DealContract::for($deal)->code;
        $this->assertNotNull($code);
        $this->assertStringContainsString('исправленный', $this->get($this->crm.'/work/deals/'.$deal->id.'/dkp.pdf')->assertOk()->getContent());
        $this->get($this->crm.'/work/deals/'.$deal->id.'/dkp.docx')->assertNotFound();

        app(ShowToManager::class)->contract($deal, $this->admin);
        $this->assertSame($code, DealContract::for($deal->fresh())->code);
        $this->actingAs($this->manager);
        $this->assertStringContainsString('исправленный', $this->get(config('app.url').'/deals/'.$deal->id.'/dkp.pdf')->assertOk()->getContent());

        // Отправленный не правится и не возвращается к сформированному — сначала «Отозвать».
        $this->assertFalse(EditContract::allows($deal->fresh()));
        $this->actingAs($this->admin);
        $this->post($this->crm.'/work/deals/'.$deal->id.'/contract/recall')->assertRedirect();
        $this->assertNull(DealContract::for($deal->fresh())->shown_at);
        $this->assertSame($code, DealContract::for($deal->fresh())->code);
        Notification::assertSentTo($this->manager, DocRecalledNotice::class);
        $this->actingAs($this->manager);
        $this->get(config('app.url').'/deals/'.$deal->id.'/dkp.pdf')->assertNotFound();

        // Отзыв убирает и заполненный файл (26.11.2026): договор снова из данных сделки.
        $this->actingAs($this->admin);
        $this->assertFalse(ContractEdit::has($deal->fresh()));

        // «Вернуть сформированный» без отзыва — тоже снова из данных сделки.
        $this->post($this->crm.'/work/deals/'.$deal->id.'/contract/edited', ['file' => UploadedFile::fake()->createWithContent('dogovor.pdf', '%PDF-1.4 исправленный')])->assertRedirect();
        $this->assertTrue(ContractEdit::has($deal->fresh()));
        $this->delete($this->crm.'/work/deals/'.$deal->id.'/contract/edited')->assertRedirect();
        $this->assertFalse(ContractEdit::has($deal->fresh()));
        // PDF собирает LibreOffice (в тестах его нет) — кэш по отпечатку Word, тот же ключ, что у `Dkp\Contract::pdf`.
        Cache::put(Contract::pdfKey(Contract::build($deal->fresh())), '%PDF-1.4 dkp', 60);
        $this->assertStringStartsWith('%PDF', $this->get($this->crm.'/work/deals/'.$deal->id.'/dkp.pdf')->assertOk()->getContent());
        $this->assertStringStartsWith('PK', $this->get($this->crm.'/work/deals/'.$deal->id.'/dkp.docx')->assertOk()->getContent());

        // Приложен подписанный — отозвать отправленный нельзя.
        app(ShowToManager::class)->contract($deal->fresh(), $this->admin);
        $deal->fresh()->addMediaFromString('signed')->usingFileName('signed.pdf')->toMediaCollection('signed_contract');
        $this->assertFalse(ShowToManager::canRecallContract($deal->fresh()));
    }

    public function test_edited_contract_turns_stale_when_deal_data_changes(): void
    {
        $deal = $this->deal();
        $this->actingAs($this->admin);
        $this->post($this->crm.'/work/deals/'.$deal->id.'/contract/edited', ['file' => UploadedFile::fake()->createWithContent('dogovor.pdf', '%PDF-1.4')])->assertRedirect();
        $this->assertFalse(ContractEdit::stale($deal->fresh()));
        $deal->offer->car->update(['color' => 'Чёрный']);
        $this->assertTrue(ContractEdit::stale($deal->fresh()));
    }

    public function test_word_lines_keep_values_on_them(): void
    {
        $deal = $this->deal();
        $xml = Contract::build($deal)->xml();
        // Линии — подчёркнутой табуляцией и неразрывными пробелами, значение — подчёркнутым текстом в линии, таблица ТС рамкой,
        // акт — своим разделом (с новой страницы), «ОБРАЗЕЦ» нет.
        $this->assertStringContainsString('<w:u w:val="single" w:color="000000"/><w:lang w:val="ru-RU"/></w:rPr><w:t xml:space="preserve">'."\u{00a0}", $xml);
        $this->assertMatchesRegularExpression('/<w:u w:val="single"[^>]*\/><w:lang w:val="ru-RU"\/><\/w:rPr><w:t xml:space="preserve">Файзулаев Комил<\/w:t>/u', $xml);
        $this->assertStringContainsString('<w:insideH w:val="single"', $xml);
        $this->assertSame(2, substr_count($xml, '<w:sectPr>'));
        $this->assertStringNotContainsString('ОБРАЗЕЦ', $xml);
        // Данные сделки жёлтым — только в Word на скачивание; PDF и отпечаток (эта разметка) — без. Наши реквизиты — без.
        $this->assertStringNotContainsString('w:highlight', $xml);
        $word = Contract::build($deal, marks: true)->xml();
        $this->assertMatchesRegularExpression('/<w:highlight w:val="yellow"\/><w:u [^>]*\/><w:lang w:val="ru-RU"\/><\/w:rPr><w:t xml:space="preserve">Файзулаев Комил<\/w:t>/u', $word);
        $this->assertDoesNotMatchRegularExpression('/<w:highlight[^>]*\/>(?:<w:u [^>]*\/>)?<w:lang w:val="ru-RU"\/><\/w:rPr><w:t xml:space="preserve">[^<]*ПРАЙМ/u', $word);
    }

    /** Окно скачивания (22.12.2026): сотруднику CRM без жёлтого и линий, менеджеру с ними, выбранное в окне главнее. */
    public function test_download_window_choice_and_defaults(): void
    {
        $deal = $this->deal();
        $yellow = 'w:highlight w:val="yellow"';
        $line = '~<w:u [^>]*/><w:lang w:val="ru-RU"/></w:rPr><w:t xml:space="preserve">Файзулаев Комил</w:t>~u';
        $word = function (string $url): string {
            $path = tempnam(sys_get_temp_dir(), 'dkp');
            file_put_contents($path, $this->get($url)->assertOk()->getContent());
            $zip = new \ZipArchive;
            $zip->open($path);
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();
            unlink($path);

            return $xml;
        };
        $print = Contract::fingerprint($deal);

        $crm = $this->crm.'/work/deals/'.$deal->id.'/dkp.docx';
        $this->actingAs($this->admin);
        $xml = $word($crm);
        $this->assertStringNotContainsString($yellow, $xml);
        $this->assertStringContainsString('Файзулаев Комил', $xml);
        $this->assertDoesNotMatchRegularExpression($line, $xml);
        // Пустые поля — линией и без подчёркиваний.
        $this->assertMatchesRegularExpression('~<w:u [^>]*/><w:lang w:val="ru-RU"/></w:rPr><w:t xml:space="preserve">\x{00a0}{3,}</w:t>~u', $xml);
        $xml = $word($crm.'?marks=1&lines=1');
        $this->assertStringContainsString($yellow, $xml);
        $this->assertMatchesRegularExpression($line, $xml);

        app(ShowToManager::class)->contract($deal->fresh(), $this->admin);
        $this->actingAs($this->manager);
        $site = config('app.url').'/deals/'.$deal->id.'/dkp.docx';
        $xml = $word($site);
        $this->assertStringContainsString($yellow, $xml);
        $this->assertMatchesRegularExpression($line, $xml);
        $xml = $word($site.'?marks=0&lines=0');
        $this->assertStringNotContainsString($yellow, $xml);
        $this->assertDoesNotMatchRegularExpression($line, $xml);

        // Флаги не остались в воркере, отпечаток от вида не зависит, PDF двух видов — разными ключами.
        $this->assertSame($print, Contract::fingerprint($deal));
        $this->assertNotSame(Contract::pdfKey(Contract::build($deal)), Contract::pdfKey(Contract::build($deal, lines: false)));
    }
}

<?php

namespace Tests\Feature;

use App\Cars\OwnerContacts;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PostMessage;
use App\Mail\Message;
use App\Mail\Reading\ReadLetter;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\FillFromLetter;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Disclosures;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\OwnerPhones;
use App\Offers\SupplierPhones;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Номер сотрудника поставщика менеджеру не уходит никогда (03.12.2026, сделка 578: «Тел. 8 (995) …» из подписи специалиста
 * Т-Страхования встал первым контактом владельца, менеджер позвонил ей; владелец: «он уйдёт с ними напрямую работать»). Утечка
 * молчаливая и дорогая. Письма — того же вида, что у Т-Страхования, номера и имена вымышлены.
 */
class SupplierPhoneTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = '79001112233';    // «Тел. 8 (900) 111-22-33» в подписи

    private const OWNER = '79004445566';    // клиент

    private User $admin;

    private User $manager;

    private int $account;

    /** @return array{Offer, Deal} */
    private function deal(): array
    {
        Storage::fake('private');
        Notification::fake();
        SupplierPhones::forget(); // память процесса прошлого теста
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Менеджер', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Т-Страхование тест', 'senders' => ['tinsurance.ru']]);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::TBank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => 'AUT-26-111111', 'floor_price' => 300000, 'owner_price' => 300000, 'asking_price' => 400000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 400000), $this->admin, 0, scheme: DealScheme::OwnerDkp);
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);

        return [$offer->fresh(), $deal->fresh()];
    }

    private function letter(Offer $offer, string $text): Message
    {
        $thread = \App\Mail\Thread::create(['account_id' => $this->account, 'subject' => $offer->claim_ref, 'offer_id' => $offer->id, 'last_message_at' => now()]);
        $m = Message::create(['account_id' => $this->account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_name' => 'Olga Petrova',
            'from_email' => 'o.petrova@tinsurance.ru', 'date_at' => now(), 'subject' => $offer->claim_ref, 'text_body' => $text]);
        app(ReadLetter::class)->apply($m);

        return $m->fresh();
    }

    /** Ответ специалиста: контакт клиента, ниже — её подпись с телефоном (как письмо 9715). */
    private const REPLY = "Документы во вложении\nИванов Пётр Сергеевич\n+7(900)444-55-66\nСпециалист\nОльга Петрова\n[gfg]\nТел. 8 (900) 111-22-33\nE-mail: o.petrova@tinsurance.ru";

    public function test_signature_phone_never_becomes_owner_contact(): void
    {
        [$offer, $deal] = $this->deal();
        $m = $this->letter($offer, self::REPLY);
        SupplierPhones::learn($m, $offer->car_id);
        app(FillFromLetter::class)($offer, $m);

        $this->assertTrue(SupplierPhones::has(self::STAFF));
        $this->assertSame([self::OWNER], array_map(fn ($c) => \App\Support\Phone::normalize($c['phone']), OwnerContacts::of($offer->fresh())));
        $this->assertSame(['+7 900 444-55-66'], OwnerPhones::for($m));
        $phones = collect(Disclosures::proposals($deal, collect([$m])))->where('kind', 'phone')->pluck('value')->all();
        $this->assertSame(['+7 900 444-55-66'], $phones);
        $this->assertStringNotContainsString('111-22-33', Disclosures::letterText($m));
        // «Ваш представитель набрал меня…» — одна подпись, контакта нет.
        $only = $this->letter($offer, "Ваш представитель набрал меня, передайте ему контакт клиента\nСпециалист\nОльга Петрова\nТел. 8 (900) 111-22-33");
        $this->assertSame([], OwnerPhones::for($only));
        $this->assertArrayNotHasKey('insured_phone', $only->fields());
        // Короткий ответ: контакт клиента строкой прямо над подписью с адресом — не номер поставщика.
        $short = $this->letter($offer, "Иванов Пётр +7 900 555-66-77\nОльга Петрова\nE-mail: o.petrova@tinsurance.ru");
        $this->assertSame([], SupplierPhones::ofLetter($short));
    }

    public function test_registry_hides_contact_that_already_leaked_into_the_card(): void
    {
        [$offer] = $this->deal();
        $offer->carRecord()->forceFill(OwnerContacts::fields([['name' => null, 'phone' => '+7 900 111-22-33'], ['name' => 'Иванов', 'phone' => '+7 900 444-55-66']]))->save();

        SupplierPhones::add(self::STAFF, $offer->vendor_id, SupplierPhones::MANUAL);

        $car = $offer->carRecord()->fresh();
        $this->assertSame([['name' => 'Иванов', 'phone' => '+7 900 444-55-66']], OwnerContacts::of($car));
        $this->assertSame('+7 900 444-55-66', $car->insured_phone);
        $this->assertNull($car->insured_phone2);
        // Прежнее поле, записанное мимо списка, тоже не читается и не пишется.
        $car->forceFill(['insured_contacts' => null, 'insured_phone' => '89001112233'])->save();
        $this->assertNull($car->fresh()->getAttributes()['insured_phone']);
        // «Снять отметку» возвращает убранное на место.
        $this->assertSame(1, SupplierPhones::remove(self::STAFF));
        $this->assertSame(['+7 900 111-22-33'], collect(OwnerContacts::of($car->fresh()))->pluck('phone')->all());
    }

    public function test_nothing_with_supplier_phone_reaches_the_manager(): void
    {
        [$offer, $deal] = $this->deal();
        SupplierPhones::add(self::STAFF, $offer->vendor_id, SupplierPhones::MANUAL);

        // «Сообщение менеджеру» с номером — отказ, показа нет.
        $this->actingAs($this->admin)->put('http://'.config('xcar.crm_host').'/work/deals/'.$deal->id.'/manager-view', ['text' => 'Звоните Ольге 8 900 111 22 33'])
            ->assertSessionHasErrors('view');
        $this->assertSame(0, DB::table('deal_disclosures')->count());
        // Ручной ввод в контакты владельца — ошибкой поля.
        $this->actingAs($this->admin)->put('http://'.config('xcar.crm_host').'/offers/'.$offer->number, ['_fields' => ['contacts'], 'contacts' => [['name' => 'Ольга', 'phone' => '+7 900 111-22-33']]])
            ->assertSessionHasErrors('contacts.0.phone');
        // Сотрудник в чат сделки менеджеру — отказ; сообщение площадки — номер вырезан.
        $chat = app(OpenChat::class)($offer, $this->manager, greet: false);
        try {
            app(PostMessage::class)($chat, $this->admin, 'Контакт: 8 (900) 111-22-33');
            $this->fail('Сообщение с номером поставщика ушло менеджеру');
        } catch (ValidationException) {
        }
        $said = app(\App\Chats\Actions\PlatformMessage::class)($chat, "Контакт для получения ТС\n+7 900 111-22-33\n+7 900 444-55-66");
        $this->assertStringNotContainsString('111-22-33', (string) $said->text);
        $this->assertStringContainsString('444-55-66', (string) $said->text);
    }

    public function test_phone_in_letters_about_two_cars_is_supplier(): void
    {
        [$offer] = $this->deal();
        $cars = [$offer, ...array_map(fn ($i) => Offer::create(['vendor_id' => $offer->vendor_id, 'claim_ref' => 'AUT-26-22222'.$i]), [1, 2])];
        $yard = "Добрый день! По вывозу звоните на стоянку 8 (900) 777-88-99\nОльга Петрова";
        // Клиент с несколькими машинами — не сотрудник, сколько бы машин ни было.
        $client = "Просьба связаться с клиентом. Тел. клиента: +7 900 555-66-77 Симонова Екатерина\nОльга Петрова";
        foreach ($cars as $i => $o) {
            SupplierPhones::learn($this->letter($o, $yard), $o->car_id);
            SupplierPhones::learn($this->letter($o, $client), $o->car_id);
            $this->assertSame($i === 2, SupplierPhones::has('79007778899'));
        }
        $this->assertFalse(SupplierPhones::has('79005556677'));
        // Номер сотрудника XCAR в реестр не идёт: ему звонить можно.
        $this->assertFalse(SupplierPhones::add('79000000001', null, SupplierPhones::MANUAL));
    }
}

<?php

namespace Tests\Feature;

use App\Cars\Settlement;
use App\Mail\Message;
use App\Mail\Thread;
use App\Park\Actions\SetCity;
use App\Park\City;
use App\Park\CityGuess;
use App\Park\Request;
use App\Park\RequestType;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Park\Yard;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Город заявки парковки (`Park\CityGuess`, 27.10.2026): заявка ВСК из Питера встала в Москву, и питерский управляющий её
 * не видел — ошибка молчит, а машину никто не принимает. Не уверены — видна всем городам; решение человека не
 * перетирается; принятая — город парковки.
 */
class ParkCityTest extends TestCase
{
    use RefreshDatabase;

    private int $moscow;

    private int $spb;

    private Vendor $vendor;

    private int $account;

    protected function setUp(): void
    {
        parent::setUp();
        // Справочник мест приходит миграцией — города те же, что на проде.
        $this->moscow = City::main();
        $this->spb = Settlement::where('name', 'Санкт-Петербург')->orderBy('rank')->orderBy('id')->value('id')
            ?? Settlement::create(['name' => 'Санкт-Петербург', 'region_id' => 78, 'rank' => 1])->id;
        Yard::create(['name' => 'Измайловский лес', 'is_active' => true, 'settlement_id' => $this->moscow]);
        Yard::create(['name' => 'Краснопутиловская', 'is_active' => true, 'settlement_id' => $this->spb]);
        $this->vendor = Vendor::create(['name' => 'ВСК тест']);
        // Ящики парковки `City` помнит на процесс — у каждого теста они свои.
        (new \ReflectionProperty(City::class, 'parkAccounts'))->setValue(null, null);
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'storage', 'title' => 'storage', 'email' => 'storage@xcar.ru', 'scope' => 'park',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
    }

    /** Заявка из письма отправителя: ТС ждёт приёма, город решает дверь. */
    private function request(string $from, array $fields = [], string $subject = 'приём'): Vehicle
    {
        $vehicle = Vehicle::create(['vendor_id' => $this->vendor->id, 'state' => VehicleState::Expected]);
        $letter = Message::create(['account_id' => $this->account, 'direction' => 'in', 'from_email' => $from, 'subject' => $subject,
            'parsed' => ['fields' => collect($fields)->map(fn ($v) => ['value' => $v, 'source' => 'body'])->all()]]);
        Request::create(['vehicle_id' => $vehicle->id, 'type' => RequestType::Intake, 'letter_id' => $letter->id]);

        return $vehicle->refresh();
    }

    /** Отправитель, чьи прошлые машины приняли на парковку этого города. */
    private function history(string $from, int $city): void
    {
        $v = $this->request($from);
        $v->forceFill(['yard_id' => Yard::where('settlement_id', $city)->value('id')])->save();
    }

    public function test_address_in_letter_decides_city(): void
    {
        $v = $this->request('neshicheva.spb@vsk.ru', ['address' => 'г. Санкт-Петербург, Пулковское шоссе']);

        $this->assertSame([$this->spb, 'letter'], [(int) $v->city_id, $v->city_source]);
    }

    public function test_sender_with_one_city_goes_there_and_mixed_is_seen_by_all(): void
    {
        $this->history('akondratov@vsk.ru', $this->moscow);
        $this->assertSame($this->moscow, (int) $this->request('akondratov@vsk.ru')->city_id);

        $this->history('mixed@vsk.ru', $this->moscow);
        $this->history('mixed@vsk.ru', $this->spb);
        $unsure = $this->request('mixed@vsk.ru');
        $this->assertNull($unsure->city_id);

        // Питерский управляющий видит ТС без города, московскую — нет.
        $keeper = User::create(['name' => 'Никита', 'phone' => '79000000043', 'roles' => [Role::Parking], 'park_city_id' => $this->spb, 'approved_at' => now()]);
        Auth::login($keeper);
        app()->instance(Surface::class, Surface::Park);
        $seen = Vehicle::pluck('id')->all();
        $this->assertContains($unsure->id, $seen);
        $this->assertNotContains(Vehicle::withoutGlobalScope(City::SCOPE)->where('city_id', $this->moscow)->whereNull('yard_id')->value('id'), $seen);
    }

    /**
     * Город — граница только на парковке (05.11.2026: Роман Корабельников, менеджер и управляющий Москвы, платил на xcar.ru
     * по ссылке, счёт без ТС парковки прятала область — «Оплатить» падало «ошибкой ЮKassa»).
     */
    public function test_city_limits_only_on_park(): void
    {
        $both = User::create(['name' => 'Роман', 'phone' => '79000000017', 'roles' => [Role::Manager, Role::Parking], 'park_city_id' => $this->moscow, 'approved_at' => now()]);
        Auth::login($both);
        app()->instance(Surface::class, Surface::Site);
        $this->assertNull(City::viewing());
        app()->instance(Surface::class, Surface::Park);
        $this->assertSame($this->moscow, City::viewing());
    }

    public function test_human_decision_survives_saves_until_intake(): void
    {
        $this->history('mixed@vsk.ru', $this->moscow);
        $this->history('mixed@vsk.ru', $this->spb);
        $v = $this->request('mixed@vsk.ru');
        $keeper = User::create(['name' => 'Никита', 'phone' => '79000000043', 'roles' => [Role::Parking], 'park_city_id' => $this->spb, 'approved_at' => now()]);

        app(SetCity::class)($v, $keeper, $this->spb);
        $v->refresh()->forceFill(['vendor_id' => Vendor::create(['name' => 'Другой'])->id])->save();
        $v->recity();
        $this->assertSame([$this->spb, CityGuess::MANUAL], [(int) $v->refresh()->city_id, $v->city_source]);

        // Управляющий решает только за свой город: московский не назначит Питер.
        $this->expectException(ValidationException::class);
        app(SetCity::class)($v, User::create(['name' => 'Москва', 'phone' => '79000000044', 'roles' => [Role::Parking], 'park_city_id' => $this->moscow, 'approved_at' => now()]), $this->spb);
    }

    public function test_yard_wins(): void
    {
        $v = $this->request('neshicheva.spb@vsk.ru', ['address' => 'г. Санкт-Петербург']);
        $v->forceFill(['yard_id' => Yard::where('settlement_id', $this->moscow)->value('id')])->save();

        $this->assertSame([$this->moscow, CityGuess::YARD], [(int) $v->refresh()->city_id, $v->city_source]);
    }

    /** Сергей (05.11.2026): весь парк, а «Заявки» — только Москва; питерская ТС в остальном парке видна, не уверены — видна. */
    public function test_requests_city_narrows_only_the_requests_list(): void
    {
        $spb = $this->request('spb@absolutins.ru', ['address' => 'г. Санкт-Петербург, Пулковское шоссе']);
        $msk = $this->request('msk@absolutins.ru', ['address' => 'г. Москва, ул. Тверская']);
        $sergey = User::create(['name' => 'Сергей', 'phone' => '79000000045', 'roles' => [Role::Parking], 'park_requests_city_id' => $this->moscow, 'approved_at' => now()]);
        $only = fn () => City::requestsList(Request::query(), $sergey)->pluck('vehicle_id')->all();

        $this->assertSame([$msk->id], $only());
        $spb->forceFill(['city_id' => null, 'city_source' => 'vendor'])->saveQuietly();
        $this->assertEqualsCanonicalizing([$msk->id, $spb->id], $only());
        // Человек с городом парковки — его город решает и заявки, поле заявок молчит.
        $sergey->update(['park_city_id' => $this->spb]);
        $this->assertCount(2, $only());

        $sergey->update(['park_city_id' => null]);
        $spb->forceFill(['city_id' => $this->spb])->saveQuietly();
        $this->actingAs($sergey)->get(Surface::Park->url('/requests?preset=all'))->assertOk();
        $this->assertSame(2, Vehicle::count());
    }

    /**
     * Признак Питера (21.12.2026, владелец: «чтобы не было, что письмо для Питера пришло, а он его не видит — катастрофа»):
     * новый питерский эксперт пишет с адреса, что раньше вёл только московские машины, — ТС видят оба города.
     */
    public function test_spb_mark_turns_moscow_guess_into_unsure(): void
    {
        $this->history('expert@alfastrah.ru', $this->moscow);
        $marked = $this->request('expert@alfastrah.ru', subject: 'заявка на прием ТС 7858/046/01209/26 Джетур Дашинг С764ВО198');
        $this->assertSame([null, 'mark'], [$marked->city_id, $marked->city_source]);

        // «Ленинградское шоссе» — Москва; госномер 77-го региона — тоже.
        $this->assertSame($this->moscow, (int) $this->request('expert@alfastrah.ru', ['address' => 'г. Москва, Ленинградское шоссе, 5'])->city_id);
        $this->assertSame($this->moscow, (int) $this->request('expert@alfastrah.ru', subject: 'приём Х598АХ777')->city_id);

        $nikita = User::create(['name' => 'Никита', 'phone' => '79000000043', 'roles' => [Role::Parking], 'park_city_id' => $this->spb, 'approved_at' => now()]);
        Auth::login($nikita);
        app()->instance(Surface::class, Surface::Park);
        $this->assertContains($marked->id, Vehicle::pluck('id')->all());
    }

    public function test_marks(): void
    {
        foreach (['г. Санкт-Петербург', 'СПб, Пулковское', 'в Питере', 'Ленинградская обл., Всеволожский р-н', 'ЛенОбл', 'Колпино',
            'Краснопутиловская 69', 'У040ЕС47', 'М247КС147', 'x 123 ab 198', '785R/046/01637/26'] as $text) {
            $this->assertSame([$this->spb], City::marks($text), $text);
        }
        foreach (['г. Москва, Ленинградское шоссе', 'Ленинградский проспект', 'Р876РМ716', 'XTA219040R0995677', '0760/046/21068/26',
            'Пушкин Александр', 'спбанк'] as $text) {
            $this->assertSame([], City::marks($text), $text);
        }
    }

    /** Почта парковки: ветка с признаком Питера, неизвестный отправитель — Питеру видны; рассылка без вендора и московская — нет. */
    public function test_spb_sees_marked_and_unknown_threads(): void
    {
        $this->history('akondratov@vsk.ru', $this->moscow);
        Once::flush(); // город вендора запомнен до его истории — в жизни это другой запрос
        $thread = fn (array $attrs, string $from, ?string $intent = null) => tap(Thread::forceCreate(['account_id' => $this->account, 'subject' => 't', 'messages_count' => 1, 'last_intent' => $intent, 'last_message_at' => now()] + $attrs),
            fn ($t) => Message::create(['account_id' => $this->account, 'thread_id' => $t->id, 'direction' => 'in', 'from_email' => $from, 'subject' => 't']));
        $moscow = $thread(['vendor_id' => $this->vendor->id], 'akondratov@vsk.ru');
        $marked = $thread(['vendor_id' => $this->vendor->id, 'mark_city_id' => $this->spb], 'akondratov@vsk.ru');
        $unknown = $thread([], 'new@lizing.ru', 'intake');
        $spam = $thread([], 'info@biz.mail.ru', 'auto');

        app()->instance(Surface::class, Surface::Park);
        Auth::login(User::create(['name' => 'Никита', 'phone' => '79000000043', 'roles' => [Role::Parking], 'park_city_id' => $this->spb, 'approved_at' => now()]));
        $this->assertEqualsCanonicalizing([$marked->id, $unknown->id], Thread::pluck('id')->all());

        Auth::login(User::create(['name' => 'Роман', 'phone' => '79000000017', 'roles' => [Role::Parking], 'park_city_id' => $this->moscow, 'approved_at' => now()]));
        $this->assertEqualsCanonicalizing([$moscow->id, $marked->id, $unknown->id, $spam->id], Thread::pluck('id')->all());
    }
}

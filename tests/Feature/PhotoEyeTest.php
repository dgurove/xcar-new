<?php

namespace Tests\Feature;

use App\Media\Hidden;
use App\Offers\Offer;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Глаз пачкой и состоянием (17.12.2026, сотрудники: «нажал раскрыть, перелистнул — не открылась, вернулся, нажал — закрылась»):
 * повтор того же запроса ничего не переворачивает, ответ пустой, смена главного кадра — id заголовком, а не весь ряд.
 */
class PhotoEyeTest extends TestCase
{
    use RefreshDatabase;

    public function test_eye_batch_sets_state_and_reports_new_main(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        Storage::fake('public');
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $offer = Offer::create(['vendor_id' => Vendor::create(['name' => 'Альфа тест'])->id]);
        foreach (range(1, 4) as $i) {
            $offer->addMedia(UploadedFile::fake()->image("p{$i}.jpg", 200, 150))->toMediaCollection('photos');
        }
        $offer = $offer->fresh();
        [$a, $b, $c] = $offer->photos()->take(3)->values()->all();
        $this->assertSame($a->id, $offer->mainPhoto()?->id);
        $url = 'http://crm.xcar.localhost/offers/'.$offer->number.'/media/visibility';

        // Скрыли главный и третий: ответ пустой, новый главный — заголовком.
        $r = $this->actingAs($admin)->post($url, ['photos' => [$a->id => 1, $c->id => 1]])->assertNoContent();
        $this->assertSame((string) $b->id, $r->headers->get('X-Main-Photo'));
        $this->assertTrue(Hidden::is($a->fresh()));
        $this->assertTrue(Hidden::is($c->fresh()));
        $this->assertFalse(Hidden::is($b->fresh()));

        // Тот же запрос второй раз (повтор, ответ не по порядку) — ничего не переворачивает, главный тот же.
        $r = $this->actingAs($admin)->post($url, ['photos' => [$a->id => 1, $c->id => 1]])->assertNoContent();
        $this->assertNull($r->headers->get('X-Main-Photo'));
        $this->assertTrue(Hidden::is($a->fresh()));

        // Чужой id в пачке не трогается.
        $this->actingAs($admin)->post($url, ['photos' => [999999 => 1, $a->id => 0]])->assertNoContent();
        $this->assertFalse(Hidden::is($a->fresh()));
    }

    /**
     * Кадр, что доложил Мигторг или письмо к разобранным фото, — закрыт (24.12.2026, Tank 300 AUT-26-950262: пять кадров легли
     * открытыми в вернувшийся черновик, менеджер увидел их в сделке); исполнителю-менеджеру вывоз закрытое тоже не открывает.
     */
    public function test_late_frames_of_sorted_car_stay_closed(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        Storage::fake('public');
        $offer = Offer::create(['vendor_id' => Vendor::create(['name' => 'Т тест'])->id]);
        foreach (range(1, 2) as $i) {
            $offer->addMedia(UploadedFile::fake()->image("p{$i}.jpg", 200, 150))->toMediaCollection('photos');
        }
        $offer = $offer->fresh();
        // Новый черновик, фото никто не трогал — кадр виден сразу; письмом скрытый кадр разбором не считается.
        $this->assertSame([], Hidden::late($offer));
        [$a, $b] = $offer->photos()->all();
        $a->setCustomProperty('hidden', true)->save();
        $this->assertSame([], Hidden::late($offer->fresh()));
        // Глаз нажал человек — доложенное закрыто; так же у машины, которую уже показывали.
        Hidden::apply([$b], [$b->id => 1]);
        $this->assertSame(['hidden' => true], Hidden::late($offer->fresh()));
        $this->assertSame(['hidden' => true], Hidden::fromLetter($offer->fresh()));
        $this->assertSame([], Hidden::incoming($offer->fresh()));
        Hidden::apply([$a->fresh(), $b->fresh()], [$a->id => 0, $b->id => 0]);
        $this->assertSame([], Hidden::late($offer->fresh()));
        $offer->forceFill(['published_at' => now()])->save();
        $this->assertSame(['hidden' => true], Hidden::late($offer->fresh()));

        Hidden::apply([$a->fresh()], [$a->id => 1]);
        $manager = User::create(['name' => 'Денис', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $driver = User::create(['name' => 'Алексей', 'phone' => '79000000003', 'roles' => [Role::Driver], 'approved_at' => now()]);
        $task = fn (User $who) => (new \App\Logistics\Transport(['car_id' => $offer->car_id]))->forceFill(['state' => 'assigned', 'executor_id' => $who->id]);
        $this->assertFalse(\App\Logistics\FileAccess::forExecutor($task($manager), $a->fresh()));
        $this->assertTrue(\App\Logistics\FileAccess::forExecutor($task($manager), $b->fresh()));
        $this->assertTrue(\App\Logistics\FileAccess::forExecutor($task($driver), $a->fresh()));
        // Ведущий открыл глазом исполнителю — видно.
        \App\Logistics\FileAccess::toggle($a->fresh(), 'executor', $task($manager));
        $this->assertTrue(\App\Logistics\FileAccess::forExecutor($task($manager), $a->fresh()));
    }
}

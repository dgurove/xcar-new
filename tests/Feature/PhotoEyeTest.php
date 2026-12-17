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
}

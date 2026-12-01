<?php

namespace Tests\Feature;

use App\Logistics\Actions\OpenPickup;
use App\Offers\Offer;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * «Удалить» документ машины (01.12.2026, `Media\PaperDelete`): свой удаляется в CRM и в логистике, из письма — 403 (письмо
 * подгрузит его снова), исполнитель вывоза не удаляет.
 */
class PaperDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_own_paper_deletes_mail_paper_does_not(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000031', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $driver = User::create(['name' => 'Водитель', 'phone' => '79000000032', 'roles' => [Role::Driver], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк удаление']);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '123456-26', 'floor_price' => 500000])->fresh();
        $car = $offer->fresh()->carRecord();
        $paper = fn (string $name, ?string $source) => $car->addMediaFromString('%PDF '.$name)->usingFileName($name.'.pdf')
            ->withCustomProperties(array_filter(['sha' => sha1($name), 'source' => $source]))->toMediaCollection('papers');
        $mail = $paper('Акт из письма', 'mail');
        $own = $paper('Договор руками', null);
        $own2 = $paper('Акт из логистики', 'logistics');

        // CRM: из письма — нет, своё — да.
        $this->actingAs($admin)->delete('http://crm.xcar.localhost/offers/'.$offer->number.'/media/'.$mail->id)->assertForbidden();
        $this->assertNotNull(Media::find($mail->id));
        $this->actingAs($admin)->delete('http://crm.xcar.localhost/offers/'.$offer->number.'/media/'.$own->id);
        $this->assertNull(Media::find($own->id));

        // Логистика: ведущий — своё да, из письма нет; исполнитель — никак.
        $t = app(OpenPickup::class)($offer->fresh(), $admin);
        $t->update(['executor_id' => $driver->id, 'state' => 'assigned']);
        $this->actingAs($driver)->delete('http://logistics.xcar.localhost/transports/'.$t->id.'/files/'.$own2->id)->assertNotFound();
        $this->assertNotNull(Media::find($own2->id));
        $this->actingAs($admin)->delete('http://logistics.xcar.localhost/transports/'.$t->id.'/files/'.$mail->id)->assertForbidden();
        $this->actingAs($admin)->delete('http://logistics.xcar.localhost/transports/'.$t->id.'/files/'.$own2->id)->assertRedirect();
        $this->assertNull(Media::find($own2->id));
        $this->assertNotNull(Media::find($mail->id));
    }
}

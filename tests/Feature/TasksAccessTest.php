<?php

namespace Tests\Feature;

use App\Tasks\Kind;
use App\Tasks\Task;
use App\Users\Role;
use App\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Доступ к задачам (13.12.2026): чужую задачу передаёт только админ; менеджер в XCAR Tasks видит только свои дела; на хостах
 * парковки и партнёра задач нет; главная CRM — задачи, старые ссылки на список — в «Предложения».
 */
class TasksAccessTest extends TestCase
{
    use RefreshDatabase;

    private const CRM = 'http://crm.xcar.localhost';

    private const TASKS = 'http://tasks.xcar.localhost';

    public function test_access(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $liza = User::create(['name' => 'Лиза', 'phone' => '79000000003', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $alina = User::create(['name' => 'Алина', 'phone' => '79000000004', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Макаров Дмитрий', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $other = User::create(['name' => 'Тужиков Евгений', 'phone' => '79000000005', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $mk = function (Kind $kind, User $user, string $title) {
            $t = Task::create(['key' => 'test:'.$title, 'kind' => $kind, 'origin' => 'system', 'title' => $title, 'due_at' => now()->addHour()]);
            $t->users()->sync([$user->id]);

            return $t;
        };
        $lizas = $mk(Kind::Reply, $liza, 'Прочитать ответ поставщика');
        $mk(Kind::Manager, $manager, 'Оплатить подбор');
        $mk(Kind::Manager, $other, 'Приложить договор');

        // Главная CRM — задачи; старая ссылка на список — в «Предложения» (гостю — сначала вход).
        $this->get(self::CRM.'/?preset=bids&peek=5')->assertRedirect('/login');
        $this->actingAs($liza)->get(self::CRM.'/?preset=bids&peek=5')->assertRedirect('/offers?peek=5&preset=bids');
        $this->actingAs($liza)->get(self::CRM.'/')->assertOk()->assertSee('Прочитать ответ поставщика');

        // Чужую передаёт только админ.
        $this->actingAs($alina)->post(self::CRM.'/tasks/'.$lizas->id.'/pass', ['users' => [$alina->id]])->assertForbidden();
        $this->actingAs($admin)->post(self::CRM.'/tasks/'.$lizas->id.'/pass', ['users' => [$alina->id]])->assertRedirect();
        $this->assertSame([$alina->id], $lizas->fresh()->users()->pluck('users.id')->all());
        // Системную «Готово» не закрыть.
        $this->actingAs($alina)->post(self::CRM.'/tasks/'.$lizas->id.'/done')->assertForbidden();

        // Менеджер в XCAR Tasks — только свои дела; CRM ему закрыта.
        $this->actingAs($manager)->get(self::TASKS.'/')->assertOk()->assertSee('Оплатить подбор')->assertDontSee('Приложить договор')->assertDontSee('Прочитать ответ');
        $this->actingAs($manager)->post(self::TASKS.'/tasks', ['title' => 'x', 'users' => [$liza->id]])->assertNotFound();

        // Парковка и партнёр задач не знают.
        foreach (['http://park.xcar.localhost/tasks', 'http://b2b.xcar.localhost/tasks', 'http://park.xcar.localhost/settings/tasks'] as $url) {
            $this->assertContains($this->actingAs($admin)->get($url)->status(), [403, 404], $url);
        }
    }
}

<?php

namespace Tests\Feature;

use App\Users\Role;
use App\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Корень CRM — задачи (13.12.2026, `Http\Tasks\TaskController`; с 17.11 до 13.12 — редирект на `/offers`). Молча ломается то, чего
 * глазами не увидеть: старые ссылки на список (`/?preset=…` в Telegram и пушах), вход не к задачам, логотип не к ним.
 */
class CrmHomeTest extends TestCase
{
    use RefreshDatabase;

    private const CRM = 'http://crm.xcar.localhost';

    public function test_root_is_tasks_and_logo_leads_there(): void
    {
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Катя', 'phone' => '79000000050', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $moderator = User::create(['name' => 'Мод', 'phone' => '79000000051', 'roles' => [Role::Moderator], 'approved_at' => now()]);

        // Гость с корня — на вход.
        $this->get(self::CRM.'/')->assertRedirect('/login');
        foreach ([$admin, $moderator] as $user) {
            $this->flushHeaders();
            // Старая ссылка — тот же адрес под `/offers`.
            $this->actingAs($user)->get(self::CRM.'/?preset=bids&vid=table&peek=5')->assertRedirect('/offers?peek=5&preset=bids&vid=table');
            $this->actingAs($user)->get(self::CRM.'/')->assertOk()->assertSee('Задачи');
            // Вместо логотипа — счётчик задач, ведёт к задачам; колесо вкладок — в заголовке «Предложений».
            $this->actingAs($user)->get(self::CRM.'/offers?preset=nofloor')->assertOk()->assertSee('href="/" data-controller="task-count"', false)->assertDontSee('class="header-brand', false)->assertSee('data-controller="tab-wheel"', false);
        }
        $this->actingAs($admin)->get(self::CRM.'/space/conveyor')->assertNotFound();
        auth()->logout();

        $admin->forceFill(['password' => 'secret-pass'])->save();
        $this->get(self::CRM.'/offers')->assertRedirect('/login');
        // Вход после `/offers` — туда же (intended); без него — к задачам (`Surface::home`).
        $this->post(self::CRM.'/login', ['login' => '79000000050', 'password' => 'secret-pass'])->assertRedirect('/offers');
    }
}

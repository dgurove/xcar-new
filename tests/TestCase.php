<?php

namespace Tests;

use App\Billing\Party;
use App\Http\Cabinet\PassportScanController;
use App\Offers\Actions\SyncDealInvoices;
use App\Users\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Вошёл — и на b2b тоже (16.12.2026): у b2b свой guard (`Http\Middleware\B2bSession`), а тесты входят `actingAs` без guard.
     */
    public function be(\Illuminate\Contracts\Auth\Authenticatable $user, $guard = null)
    {
        if ($guard === null) {
            $this->app['auth']->guard(\App\Http\Middleware\B2bSession::GUARD)->setUser($user);
        }

        return parent::be($user, $guard);
    }

    /**
     * Паспорт покупателя-физлица с обеими страницами скана (11.10.2026: без скана счёт ПРАЙМ и ДКП не встают) —
     * и пересборка его сделок, как после загрузки скана. Нужен `Storage::fake('private')`.
     */
    /**
     * Сотрудник проверил и нажал «Отправить менеджеру» у всех счетов сделки (16.11.2026, `ShowToManager`): без этого менеджер
     * счёта не видит, ссылки и уведомления нет. Тесты, что проверяют путь менеджера дальше, зовут это после выставления.
     */
    protected function sendToManager(\App\Offers\Deal $deal): void
    {
        $by = User::withRole(\App\Users\Role::Admin)->first();
        foreach ($deal->fresh()->issuedInvoices()->where('state', '!=', 'void')->where('kind', '!=', 'reward')->whereNull('shown_at')->get() as $invoice) {
            app(\App\Offers\Actions\ShowToManager::class)->invoice($deal->fresh(), $invoice, $by);
        }
    }

    /** Тихая сверка задач (`Sync::$silent`) — на один тест: статик переживал его, и следующий не получал `TaskNotice` (27.12.2026). */
    protected function tearDown(): void
    {
        \App\Tasks\Sync::$silent = false;
        parent::tearDown();
    }

    protected function passportFor(User $user): void
    {
        $party = Party::forUser($user);
        $party->update(['kind' => 'person', 'name' => $party->name ?: $user->name, 'birth_at' => '1985-05-05', 'passport' => '11 11 111111',
            'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-10-10', 'reg_address' => 'г. Москва']);
        foreach (array_keys(Party::PASSPORT_PAGES) as $page) {
            $party->addMediaFromString('scan')->usingFileName($page.'.jpg')->withCustomProperties(['page' => $page, 'read' => 'done'])->toMediaCollection('passport');
        }
        PassportScanController::resyncFor($user->fresh(), $user, app(SyncDealInvoices::class));
    }

    /**
     * Поставщику о покупке сообщили (24.12.2026, `SupplierLetters::contacted`): без этого шаг «Письмо о покупке» вперёд не пускает.
     */
    protected function supplierTold(\App\Offers\Offer $offer): void
    {
        $offer->log(\App\Offers\OfferEventType::Note, null, ['text' => 'Поставщику сообщили без письма', 'by_hand_template' => 0]);
    }
}

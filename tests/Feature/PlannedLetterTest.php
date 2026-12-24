<?php

namespace Tests\Feature;

use App\Mail\Account;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\SendState;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\PlannedLetter;
use App\Offers\PlannedLetters;
use App\Offers\SupplierLetters;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * «Спросить менеджера и запланировать письмо…» (27.11.2026, начальник; `Offers\PlannedLetters`): письмо шага после согласия ждёт
 * «Беру в работу» и уходит одно; отказ — не уходит. Ошибка молчалива и дорога: поставщику не ответили «актуально» или ответили,
 * хотя менеджер отказался.
 */
class PlannedLetterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private Offer $offer;

    private Deal $deal;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        config(['xcar.telegram.token' => '', 'xcar.mercure.hub' => '']);
        Notification::fake();
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Роман Корабельников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->account = Account::create(['slug' => 'deal', 'title' => 'Сделки', 'email' => 'deal@xcar.test', 'scope' => Scope::Offers, 'imap_host' => 'imap.test',
            'imap_username' => 'deal@xcar.test', 'imap_password' => 'x', 'smtp_host' => 'smtp.test', 'smtp_username' => 'deal@xcar.test', 'smtp_password' => 'x']);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $this->offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        // Марка и фото — отказ менеджера возвращает машину в продажу (`ChangeOfferState::missing`).
        $this->offer->forceFill(['state' => OfferState::Open, 'no_brand' => true])->save();
        $this->offer->addMedia(\Illuminate\Http\UploadedFile::fake()->image('1.jpg', 400, 300))->toMediaCollection('photos');
        $this->offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($this->offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $this->deal = app(AcceptBid::class)(app(PlaceBid::class)($this->offer, $this->manager, 1000000), $this->admin, scheme: DealScheme::Prime);
        $this->supplierTold($this->offer);
    }

    private function stage(): Stage
    {
        return Position::where('offer_id', $this->offer->id)->where('track', Track::Sale)->with('stage.exits.to')->firstOrFail()->stage;
    }

    /** Запланировать с «Спросить менеджера» — как «Запланировать» в окне письма. */
    private function plan(): PlannedLetter
    {
        $ask = $this->stage()->exits->firstWhere('label', 'Поставщик согласовал');
        $this->assertNotNull(PlannedLetters::letterFor($ask, $this->deal), 'после согласия есть письмо с шаблоном');

        return app(PlannedLetters::class)->plan($this->offer->fresh(), $ask, $this->account,
            ['to' => 'alfa@insurer.test', 'subject' => 'Актуально', 'body' => '<p>Подтверждаем актуальность</p>', 'offer' => $this->offer->id], $this->admin);
    }

    private function exit(string $label)
    {
        return $this->stage()->exits->firstWhere('label', $label);
    }

    /**
     * Поставщику ещё не писали (24.12.2026, Z691/046/10462/26: «Спросить менеджера и запланировать письмо» прошло шаг, а Альфе никто не
     * писал): ни спросить, ни запланировать; после письма, «сообщили сами» или ответа поставщика — можно.
     */
    public function test_step_waits_until_supplier_is_contacted(): void
    {
        $this->offer->events()->where('type', 'note')->whereNotNull('payload->by_hand_template')->delete();
        $offer = $this->offer->fresh();
        $this->assertFalse(SupplierLetters::contacted($offer));
        $ask = $this->exit('Поставщик согласовал');
        foreach ([fn () => $this->plan(), fn () => app(TakeExit::class)($offer, $ask, Actor::Staff, $this->admin)] as $try) {
            try {
                $try();
                $this->fail('прошло без обращения к поставщику');
            } catch (ValidationException $e) {
                $this->assertSame('Поставщику ещё не писали', $e->validator->errors()->first('exit'));
            }
        }
        $this->assertSame(0, PlannedLetter::count(), 'план откатился вместе с вопросом');
        $page = $this->actingAs($this->admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->assertOk();
        $page->assertDontSee('Спросить менеджера')->assertSee('Без письма, сообщили сами');

        // Письмо не поставщику не в счёт, поставщику — в счёт.
        $thread = \App\Mail\Thread::create(['account_id' => $this->account->id, 'subject' => 'x', 'offer_id' => $offer->id]);
        $write = function (string $to) use ($thread) {
            $m = Message::create(['account_id' => $this->account->id, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.test',
                'subject' => 'x', 'text_body' => 'Просьба прислать ПТС', 'date_at' => now(), 'sent_at' => now()]);
            $m->addresses()->create(['kind' => 'to', 'email' => $to]);
        };
        $write('colleague@other.test');
        $this->assertFalse(SupplierLetters::contacted($offer->fresh()));
        $offer->update(['contact_email' => 'alfa@insurer.test']);
        $write('alfa@insurer.test');
        $this->assertTrue(SupplierLetters::contacted($offer->fresh()));
        $this->actingAs($this->admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->assertOk()->assertSee('Спросить менеджера');
        $this->plan();
        $this->assertSame('Согласие менеджера', $this->stage()->name);
    }

    public function test_said_by_hand_lets_the_step_go(): void
    {
        $this->offer->events()->where('type', 'note')->whereNotNull('payload->by_hand_template')->delete();
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$this->offer->fresh()->number.'/letter-skip')->assertRedirect()->assertSessionHasNoErrors();
        app(TakeExit::class)($this->offer->fresh(), $this->exit('Поставщик согласовал'), Actor::Staff, $this->admin);
        $this->assertSame('Согласие менеджера', $this->stage()->name);
    }

    public function test_letter_waits_for_take_and_goes_once(): void
    {
        $this->assertSame('Письмо о покупке', $this->stage()->name);
        $planned = $this->plan();
        $this->assertSame('Согласие менеджера', $this->stage()->name, 'менеджера спросили той же транзакцией');
        $this->assertSame(0, Message::where('subject', 'Актуально')->count(), 'до согласия письма нет');

        // Второй план на ту же сделку — нельзя.
        try {
            app(PlannedLetters::class)->plan($this->offer->fresh(), null, $this->account, ['to' => 'x@y.test', 'subject' => 'x', 'offer' => $this->offer->id], $this->admin);
            $this->fail('второе запланированное письмо');
        } catch (ValidationException) {
        }

        app(TakeExit::class)($this->offer->fresh(), $this->exit('Беру в работу'), Actor::Manager, $this->manager);

        $planned->refresh();
        $this->assertSame(PlannedLetter::SENT, $planned->state);
        $message = Message::find($planned->message_id);
        $this->assertNotNull($message);
        $this->assertSame(SendState::Queued, $message->send_state);
        $this->assertSame($this->offer->id, $message->thread->offer_id, 'ветка — машине: письмо засчитается шагу');

        // Повтор задания и подстраховка — второго письма нет.
        app(PlannedLetters::class)->release($planned->id);
        app(PlannedLetters::class)->sweep();
        $this->assertSame(1, Message::where('subject', 'Актуально')->count());
    }

    public function test_refusal_cancels_letter(): void
    {
        $planned = $this->plan();
        app(TakeExit::class)($this->offer->fresh(), $this->exit('Отказываюсь'), Actor::Manager, $this->manager);

        $this->assertSame(PlannedLetter::CANCELLED, $planned->fresh()->state);
        $this->assertSame(0, Message::where('subject', 'Актуально')->count());
    }

    public function test_letter_written_by_hand_is_not_sent_twice(): void
    {
        $planned = $this->plan();
        // Пока менеджер думал, письмо этого шаблона ушло руками (`MarkSupplierLetter` пишет его в «Историю»).
        $this->offer->log(\App\Offers\OfferEventType::SupplierLetter, $this->admin, ['template_id' => $planned->template_id]);
        app(TakeExit::class)($this->offer->fresh(), $this->exit('Беру в работу'), Actor::Manager, $this->manager);

        $this->assertSame(PlannedLetter::CANCELLED, $planned->fresh()->state);
        $this->assertSame(0, Message::where('subject', 'Актуально')->count());
    }

    public function test_sweep_sends_when_event_was_lost(): void
    {
        $planned = $this->plan();
        // Согласие прошло, а письмо по событию не ушло (выкладка посреди, очередь упала): запись ждёт.
        \Illuminate\Support\Facades\Event::forget(\App\Workflow\Events\StageEntered::class);
        app(TakeExit::class)($this->offer->fresh(), $this->exit('Беру в работу'), Actor::Manager, $this->manager);
        $this->assertSame(PlannedLetter::PENDING, $planned->fresh()->state);

        $this->travel(3)->minutes();
        app(PlannedLetters::class)->sweep();
        $this->assertSame(PlannedLetter::SENT, $planned->fresh()->state);
        $this->assertSame(1, Message::where('subject', 'Актуально')->count());
    }

    /** 18.12.2026: поставщик подключил людей, пока письмо ждало менеджера, — они в копии; убранного при планировании не возвращаем. */
    public function test_people_who_joined_after_planning_go_to_copy(): void
    {
        $thread = \App\Mail\Thread::create(['account_id' => $this->account->id, 'subject' => 'RE: 4292/046/04802/26', 'offer_id' => $this->offer->id]);
        $letter = function (string $from, array $cc, $at) use ($thread) {
            $m = Message::create(['account_id' => $this->account->id, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => $from,
                'subject' => $thread->subject, 'date_at' => $at, 'text_body' => 'Когда вывоз?']);
            $m->addresses()->create(['kind' => 'from', 'email' => $from, 'position' => 0]);
            $m->addresses()->create(['kind' => 'to', 'email' => 'deal@xcar.test', 'position' => 1]);
            foreach ($cc as $i => $e) {
                $m->addresses()->create(['kind' => 'cc', 'email' => $e, 'position' => 2 + $i]);
            }

            return $m;
        };
        $parent = $letter('alfa@insurer.test', ['removed@insurer.test'], now()->subHour());
        $ask = $this->exit('Поставщик согласовал');
        $planned = app(PlannedLetters::class)->plan($this->offer->fresh(), $ask, $this->account,
            ['to' => 'alfa@insurer.test', 'subject' => 'Актуально', 'body' => '<p>Подтверждаем актуальность</p>', 'offer' => $this->offer->id,
                'parent' => $parent->id, 'thread' => $thread->id], $this->admin);
        $letter('volokhova@insurer.test', ['osipova@insurer.test', 'removed@insurer.test', 'someone@other.test'], now()->addMinute());

        app(TakeExit::class)($this->offer->fresh(), $this->exit('Беру в работу'), Actor::Manager, $this->manager);

        $message = Message::find($planned->refresh()->message_id);
        $cc = $message->addresses()->where('kind', 'cc')->pluck('email')->map(fn ($e) => mb_strtolower($e))->all();
        // Кого поставщик сам поставил в копию, хоть и с чужого домена, — тоже (так и у «Ответить»).
        $this->assertEqualsCanonicalizing(['volokhova@insurer.test', 'osipova@insurer.test', 'someone@other.test'], $cc);
    }

    /** 24.12.2026, Андрей: «филиалу лучше не знать о наших действиях» — письмо шага после согласия только общему адресу «Реализации». */
    public function test_branch_is_not_in_copy_of_confirmation(): void
    {
        $this->offer->vendor->contacts()->create(['name' => 'Реализация', 'role' => \App\Vendors\ContactRole::Sales, 'email' => 'center@insurer.test', 'is_default' => true]);
        $this->offer->vendor->contacts()->create(['name' => 'Копия', 'role' => \App\Vendors\ContactRole::Sales, 'email' => 'always@insurer.test', 'always_cc' => true]);
        $thread = \App\Mail\Thread::create(['account_id' => $this->account->id, 'subject' => 'RE: 1', 'offer_id' => $this->offer->id, 'vendor_id' => $this->offer->vendor_id, 'last_message_at' => now()]);
        $letter = function ($at) use ($thread) {
            $m = Message::create(['account_id' => $this->account->id, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'branch@insurer.test',
                'subject' => 'RE: 1', 'date_at' => $at, 'text_body' => 'ТС у нас']);
            foreach (['from' => 'branch@insurer.test', 'to' => 'deal@xcar.test', 'cc' => 'office'.$m->id.'@insurer.test'] as $kind => $email) {
                $m->addresses()->create(['kind' => $kind, 'email' => $email, 'position' => 0]);
            }

            return $m;
        };
        $parent = $letter(now()->subHour());
        $ask = $this->exit('Поставщик согласовал');
        $confirm = PlannedLetters::letterFor($ask, $this->deal)->template_id;
        $window = fn (int $template, string $extra = '') => $this->actingAs($this->admin)->withHeaders(['Turbo-Frame' => 'letters-frame'])
            ->get("http://crm.xcar.localhost/work/mail/new?offer={$this->offer->fresh()->number}&template={$template}{$extra}")->assertOk()->getContent();

        foreach (['', '&plan='.$ask->id] as $extra) {
            $page = $window($confirm, $extra);
            preg_match('/name="to"[^>]*value="([^"]*)"/', $page, $to);
            preg_match('/name="cc"[^>]*value="([^"]*)"/', $page, $cc);
            $this->assertSame(['center@insurer.test', 'always@insurer.test'], [$to[1] ?? null, $cc[1] ?? null]);
        }
        // Другое письмо по этой машине участников не теряет.
        $other = \App\Mail\Template::create(['scope' => 'offers', 'name' => 'Другое', 'subject' => 'x', 'body' => 'Просьба отправить счёт']);
        preg_match('/name="cc"[^>]*value="([^"]*)"/', $window($other->id), $cc);
        $this->assertStringContainsString('branch@insurer.test', $cc[1]);
        $this->assertStringContainsString('office'.$parent->id.'@insurer.test', $cc[1]);

        // Филиал написал, пока письмо ждало менеджера, — в копию не встаёт.
        $planned = app(PlannedLetters::class)->plan($this->offer->fresh(), $ask, $this->account, ['to' => 'center@insurer.test', 'cc' => 'always@insurer.test',
            'subject' => 'Актуально', 'body' => '<p>Подтверждаем актуальность</p>', 'offer' => $this->offer->id, 'parent' => $parent->id, 'thread' => $thread->id], $this->admin);
        $letter(now()->addMinute());
        app(TakeExit::class)($this->offer->fresh(), $this->exit('Беру в работу'), Actor::Manager, $this->manager);
        $this->assertSame(['always@insurer.test'], Message::find($planned->refresh()->message_id)->addresses()->where('kind', 'cc')->pluck('email')->all());
    }
}

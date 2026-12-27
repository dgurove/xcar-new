<?php

namespace Tests\Feature;

use App\Chats\ManagerSays;
use App\Logistics\Transport;
use App\Mail\Attachment;
use App\Mail\Events\MessageSent;
use App\Mail\Jobs\SendMessage;
use App\Mail\Message;
use App\Mail\SendState;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\LetterAnswer;
use App\Offers\LetterTopic;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\ReplyReview;
use App\Offers\TabIndex;
use App\Tasks\Sync;
use App\Tasks\Task;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Готовый ответ поставщику и вопрос у менеджера (27.12.2026). Ошибки дорогие и молчаливые: ответ не в ту ветку, второй ответ на одно письмо,
 * вопрос, который закрыли показом менеджеру, и поставщик остался без ответа.
 */
class LetterAnswerTest extends TestCase
{
    use RefreshDatabase;

    private const CRM = 'http://crm.xcar.localhost';

    private User $admin;

    private User $manager;

    /** Показали вопрос — письмо не закрыто, задачи нет; менеджер ответил — задача снова, с его словами; закрывает ответ поставщику. */
    public function test_shown_question_waits_for_manager_and_comes_back(): void
    {
        $deal = $this->deal();
        $letter = $this->letter($deal, 'Когда планируете вывоз?');
        $this->sync();
        $this->assertSame('deal:'.$deal->offer_id.':reply:pickup', $this->task($deal)?->key);

        $this->actingAs($this->admin)->post(self::CRM.'/work/deals/'.$deal->id.'/disclose', ['text' => 'Когда заберёте машину?'])->assertRedirect()->assertSessionHasNoErrors();
        $review = ReplyReview::where('message_id', $letter->id)->sole();
        $this->assertSame(ReplyReview::ASKED, $review->state);
        $this->sync();
        $this->assertFalse(str_contains((string) $this->task($deal)?->key, ':reply:'), 'ждём менеджера — задачи по письму нет');
        $this->window($deal)->assertOk()->assertSee('Ждём ответа менеджера')->assertSee('Когда планируете вывоз?');

        // Шаг сотрудника вопрос поставщика не закрывает.
        app(EnterStage::class)($deal->offer->fresh(), $this->stage($deal, 'Оплата счёта'), by: $this->admin);
        $this->assertSame(ReplyReview::ASKED, $review->fresh()->state);

        ManagerSays::post($deal->offer, $this->manager, 'Заберу в пятницу');
        $this->assertSame(ReplyReview::PENDING, $review->fresh()->state);
        $this->sync();
        $this->assertSame('deal:'.$deal->offer_id.':reply:pickup', $this->task($deal)?->key);
        $this->window($deal)->assertSee('Менеджер ответил')->assertSee('Заберу в пятницу');

        $this->answer($deal, $letter, 'Добрый день! Заберём в пятницу.')->assertSessionHasNoErrors();
        $sent = Message::where('direction', 'out')->sole();
        $this->assertSame([$letter->thread_id, $letter->message_id, 'expert@sovcomins.ru'], [$sent->thread_id, $sent->in_reply_to, $sent->to_preview]);
        $this->assertStringContainsString('Заберём в пятницу', $sent->text_body);
        $this->assertSame(ReplyReview::PENDING, $review->fresh()->state, 'не ушло — не закрыто');
        $this->sent($sent);
        $this->assertSame(ReplyReview::DONE, $review->fresh()->state);
    }

    /** Просят подписанный договор, а его нет — «Запросить у менеджера»: просьба ему в чат, письмо ждёт, ход шага не наш. */
    public function test_ask_manager_for_missing_document(): void
    {
        $deal = $this->deal();
        $deal->offer->vendor->update(['deal_format' => 'supplier']);
        app(EnterStage::class)($deal->offer->fresh(), $this->stage($deal, 'Документы поставщику'));
        $position = $deal->fresh()->offer->position(Track::Sale);
        $position->update(['waits_for' => 'us', 'payload' => ['letter_at' => now()->subDay()->toIso8601String(), 'reply_at' => now()->toIso8601String()]]);
        $letter = $this->letter($deal, 'Пришлите подписанный ДКП, пожалуйста.');
        $this->assertSame('signed', LetterAnswer::for($deal->fresh()->offer, $letter)?->ask);
        $this->actingAs($this->admin)->post(self::CRM.'/offers/'.$deal->offer->number.'/letters/'.$letter->id.'/ask')->assertSessionHasNoErrors()->assertSessionHas('toast');
        $this->assertSame(ReplyReview::ASKED, ReplyReview::where('message_id', $letter->id)->sole()->state);
        $this->assertSame('sent', $position->fresh()->letterStatus());
        $this->assertTrue(\App\Chats\Message::where('ask', \App\Chats\Needs::SIGNED)->exists());
        $this->sync();
        $this->assertFalse(str_contains((string) $this->task($deal)?->key, ':reply:'));

        // Разбор закрыт, а ответ шага ещё ждёт — письмо не пропадает: разбор заводится снова.
        ReplyReview::where('message_id', $letter->id)->delete();
        $this->actingAs($this->admin)->post(self::CRM.'/offers/'.$deal->offer->number.'/letters/'.$letter->id.'/ask')->assertSessionHasNoErrors();
        $this->assertSame(ReplyReview::ASKED, ReplyReview::where('message_id', $letter->id)->sole()->state);
    }

    /** Менеджер молчит четыре рабочих часа — письмо снова у сотрудника; «Ответ не нужен» закрывает и то, что у менеджера. */
    public function test_silent_manager_returns_the_letter(): void
    {
        $this->travelTo(now('Europe/Moscow')->startOfWeek()->addWeek()->setTime(10, 0));
        $deal = $this->deal();
        $review = ReplyReview::where('message_id', $this->letter($deal, 'Пришлите паспорт покупателя пожалуйста.')->id)->sole();
        ReplyReview::ask(collect([$review]), $this->admin);
        $this->travel(3)->hours();
        $this->assertSame(0, ReplyReview::sweep());
        $this->travel(2)->hours();
        $this->assertSame(1, ReplyReview::sweep());
        $this->assertSame(ReplyReview::PENDING, $review->fresh()->state);

        ReplyReview::ask(collect([$review->fresh()]), $this->admin);
        $this->actingAs($this->admin)->post(self::CRM.'/work/deals/'.$deal->id.'/reviews/done?read=1&message='.$review->message_id)->assertRedirect();
        $this->assertSame(ReplyReview::DONE, $review->fresh()->state);
    }

    /** Вывезли — факт с датой одной кнопкой; второе нажатие второго письма не шлёт; факта нет — обещаний не пишем. */
    public function test_answer_by_fact_once(): void
    {
        $deal = $this->deal();
        $letter = $this->letter($deal, 'Всем привет! А это вывезли?');
        $offer = $deal->offer->fresh();
        $this->assertNull(LetterAnswer::for($offer, $letter)->text);
        $t = Transport::where('car_id', $offer->car_id)->latest('id')->first() ?? Transport::create(['car_id' => $offer->car_id, 'origin' => 'sale', 'kind' => 'pickup', 'state' => 'new']);
        $t->forceFill(['state' => 'delivered', 'picked_at' => '2026-12-18 12:00:00'])->saveQuietly();
        $answer = LetterAnswer::for($offer, $letter);
        $this->assertSame('Добрый день! Автомобиль вывезли 18.12.', $answer->text);
        $this->assertTrue($answer->plainFact());
        // «Пришлите доки» той же строкой — пачкой не отвечаем: документов ещё ждут.
        $both = LetterAnswer::for($offer, $this->letter($deal, 'Вывезли тс? Пришлите доки', review: false), LetterTopic::Pickup);
        $this->assertFalse($both->plainFact());

        $this->sync();
        $this->window($deal)->assertSee('Автомобиль вывезли 18.12.')->assertSee('/letters/'.$letter->id.'/answer', false);
        $this->actingAs($this->admin)->post(self::CRM.'/tasks/letters', ['on' => [$letter->id]])->assertSessionHas('toast', 'Ответы отправляются: 1');
        $this->answer($deal, $letter, $answer->text)->assertSessionHasErrors('answer');
        $this->assertSame(1, Message::where('direction', 'out')->count());
    }

    /** Паспорт есть — вложением; чужой сделке по тому же адресу письмо не уходит. */
    public function test_passport_is_attached_and_letter_must_be_of_this_car(): void
    {
        $deal = $this->deal();
        $deal->offer->vendor->update(['deal_format' => 'supplier']);
        Deal::whereKey($deal->id)->update(['scheme' => DealScheme::Insurer->value]);
        $deal = Deal::with('offer.vendor')->find($deal->id);
        $letter = $this->letter($deal, 'Пришлите паспорт покупателя пожалуйста.');
        // Скан — настоящая картинка: из неё собирается PDF вложения.
        $img = imagecreatetruecolor(40, 60);
        ob_start();
        imagejpeg($img);
        $jpeg = (string) ob_get_clean();
        $deal->contract->buyerParty()->getMedia('passport')->each(fn ($m) => file_put_contents($m->getPath(), $jpeg));
        \App\Offers\Actions\CheckBuyer::mark($deal->fresh(), $this->admin);
        $answer = LetterAnswer::for($deal->offer->fresh(), $letter);
        $this->assertSame(['passport'], array_keys($answer->files), (string) $answer->missing);
        // Галку сняли, а текст готовый — «во вложении» без вложения не уходит.
        $this->answer($deal, $letter, $answer->text)->assertSessionHasErrors('answer');
        $this->answer($deal, $letter, $answer->text, ['passport', 'signed'])->assertSessionHasErrors('answer');
        $this->assertSame(0, Message::where('direction', 'out')->count());
        $this->answer($deal, $letter, $answer->text, ['passport'])->assertSessionHasNoErrors();
        $this->assertSame(1, Attachment::where('message_id', Message::where('direction', 'out')->sole()->id)->where('filename', 'like', '%аспорт%')->count());

        $other = Offer::create(['vendor_id' => $deal->offer->vendor_id]);
        $this->actingAs($this->admin)->post(self::CRM.'/offers/'.$other->fresh()->number.'/letters/'.$letter->id.'/answer', ['reply_text' => 'Привет'])->assertNotFound();
    }

    /** Ошибка в «Сообщении менеджеру» не подставляет его текст в ответ поставщику. */
    public function test_manager_text_never_lands_in_supplier_answer(): void
    {
        $deal = $this->deal();
        $letter = $this->letter($deal, 'По какому адресу направить оригиналы документов?');
        $this->sync();
        $this->actingAs($this->admin)->withSession(['_old_input' => ['text' => 'Не говори поставщику про скидку']]);
        $this->window($deal)->assertOk()->assertSee('name="reply_text"', false)->assertSee('проезд Черепановых')->assertDontSee('</textarea>Не говори', false);
        preg_match('/<textarea name="reply_text"[^>]*>(.*?)<\/textarea>/su', $this->window($deal)->getContent(), $m);
        $this->assertStringNotContainsString('скидку', $m[1]);
    }

    /** «Ответ не нужен» у вопроса — контакты и файлы того же поставщика остаются делом, «спасибо» закрывается. Пустые письма с разными файлами — не двойники. */
    public function test_dismiss_keeps_what_must_be_shown(): void
    {
        $deal = $this->deal();
        $state = fn (Message $m) => ReplyReview::where('message_id', $m->id)->value('state');
        $file = fn (string $name) => tap($this->letter($deal, ''), fn (Message $m) => Attachment::create(['message_id' => $m->id, 'filename' => $name, 'mime' => 'application/pdf', 'size' => 100, 'part' => '2']));
        $contacts = $this->letter($deal, 'ТС находится на стоянке, можно забирать: Иван +7 921 111-22-33');
        [$act, $bill] = [$file('акт.pdf'), $file('письмо.pdf')];
        $read = $this->letter($deal, 'Из залога вывели');
        $ask = $this->letter($deal, 'А это вывезли?');
        $this->actingAs($this->admin)->post(self::CRM.'/work/deals/'.$deal->id.'/reviews/done?read=1&message='.$ask->id)->assertRedirect();
        $this->assertSame(['done', 'done', 'pending', 'pending', 'pending'], array_map($state, [$ask, $read, $contacts, $act, $bill]));
        $this->actingAs($this->admin)->post(self::CRM.'/work/deals/'.$deal->id.'/reviews/done?read=1&message='.$act->id)->assertRedirect();
        $this->assertSame(['done', 'pending'], array_map($state, [$act, $bill]));
    }

    /** Показали менеджеру только наш договор — вопрос поставщика всё равно ждёт; разбор закрытой сделки напоминания не глушит. */
    public function test_showing_our_contract_keeps_the_question(): void
    {
        $deal = $this->deal();
        $review = ReplyReview::where('message_id', $this->letter($deal, 'Пришлите подписанный ДКП, пожалуйста.')->id)->sole();
        app(\App\Offers\Actions\Disclose::class)($deal->fresh(), $this->admin, [], shown: true);
        $this->assertSame(ReplyReview::ASKED, $review->fresh()->state);
        app(\App\Offers\Actions\Disclose::class)($deal->fresh(), $this->admin, []);
        $this->assertSame(ReplyReview::ASKED, $review->fresh()->state);
    }

    /** Лента «Прочитать письма»: письмо целиком и что мы писали до него; «Прочитано» — только его, «Вернуть» — снова дело; просьбы в ней нет. */
    public function test_reading_feed(): void
    {
        $deal = $this->deal();
        $ours = $this->letter($deal, 'Подскажите, залог сняли?', review: false);
        $ours->forceFill(['direction' => 'out', 'from_email' => 'deal@xcar.ru', 'date_at' => now()->subDay()])->save();
        $long = 'Из залога вывели. '.str_repeat('Подробности ниже по тексту. ', 30).'Конец письма';
        $read = $this->letter($deal, $long);
        $other = $this->letter($deal, 'Должны снять в ближайшие дни');
        Message::query()->update(['parse_state' => 'parsed']);
        $this->sync();
        $this->assertTrue(\App\Offers\ReadLetters::is($this->task($deal)));
        $feed = fn () => $this->actingAs($this->admin)->get(self::CRM.'/?view=mine&open=reply_read', ['Turbo-Frame' => 'read-letters-'.$this->admin->id]);
        $feed()->assertOk()->assertSee('Конец письма')->assertSee('залог сняли?')->assertSee('Прочитаны все (2)')->assertSee('car-pill', false)->assertSee('class="chain', false);
        $this->actingAs($this->admin)->get(self::CRM.'/?view=mine')->assertOk()->assertSee('Прочитать письма')->assertSee('id="read-letters-'.$this->admin->id.'"', false);
        $this->actingAs($this->admin)->get(self::CRM.'/?view=staff&who='.$this->admin->id)->assertSee('Прочитать письма');

        // Карточка — машина, письма к прочтению — в адресе: закрываются только они.
        $base = self::CRM.'/tasks/letters/'.$deal->offer->number;
        $card = fn (string $do = '', ?array $ids = null) => $base.$do.'?letters='.implode(',', $ids ?? [$read->id]);
        $this->actingAs($this->admin)->post($card('/read'))->assertRedirect('/tasks/letters/'.$deal->offer->number.'?letters='.$read->id);
        $state = fn (Message $m) => ReplyReview::where('message_id', $m->id)->value('state');
        $this->assertSame(['done', 'pending'], [$state($read), $state($other)], 'другое письмо машины ещё не читали');
        $this->actingAs($this->admin)->get($card())->assertOk()->assertSee('Вернуть');
        $this->actingAs($this->admin)->get($card(ids: [$read->id, $other->id]))->assertOk()->assertDontSee('Вернуть')->assertSee('letters='.$other->id, false);
        $this->actingAs($this->admin)->post($card('/back'));
        $this->assertSame('pending', $state($read));
        $foreign = $this->letter($deal, 'Из залога вывели', review: false);
        $foreign->thread->update(['offer_id' => null]);
        $this->actingAs($this->admin)->post($card('/read', [$foreign->id]))->assertNotFound();

        // Тему поправили на дело — из ленты ушло, «Прочитаны все» его не закрывает.
        $this->actingAs($this->admin)->post($card('/topic'), ['topic' => 'pickup', 'message' => $read->id])->assertRedirect();
        $this->actingAs($this->admin)->post(self::CRM.'/tasks/letters/read', ['letters' => [$read->id, $other->id]]);
        $this->assertSame(['pending', 'done'], [$state($read), $state($other)]);
    }

    /** Письмо, пересланное сотрудником из личной почты, и письмо без разбора читаются так же; прочитанное не возвращается, пока открыта задача. */
    public function test_reading_forwarded_and_unreviewed_letters(): void
    {
        $deal = $this->deal();
        $this->admin->forceFill(['email' => 'katya@mail.ru'])->save();
        $forwarded = $this->letter($deal, 'Из залога вывели');
        $forwarded->forceFill(['from_email' => 'katya@mail.ru', 'parse_state' => 'parsed'])->save();
        $this->sync();
        $feed = fn () => $this->actingAs($this->admin)->get(self::CRM.'/?view=mine&open=reply_read', ['Turbo-Frame' => 'read-letters-'.$this->admin->id])->assertOk();
        $read = '/tasks/letters/'.$deal->offer->number.'/read?letters='.$forwarded->id;
        $feed()->assertSee($read, false);
        $this->actingAs($this->admin)->post(self::CRM.$read)->assertRedirect();
        $this->assertNotNull($this->task($deal), 'задача ещё открыта');
        $feed()->assertSee('Все письма прочитаны');

        app(EnterStage::class)($deal->offer->fresh(), $this->stage($deal, 'Документы поставщику'));
        $position = $deal->fresh()->offer->position(Track::Sale);
        $position->update(['waits_for' => 'us', 'payload' => ['letter_at' => now()->subDay()->toIso8601String(), 'reply_at' => now()->toIso8601String()]]);
        $bare = $this->letter($deal, 'Должны снять в ближайшие дни', review: false);
        $card = fn (string $do) => self::CRM.'/tasks/letters/'.$deal->offer->number.$do.'?letters='.$bare->id;
        $this->actingAs($this->admin)->post($card('/read'))->assertRedirect();
        $this->actingAs($this->admin)->get($card(''))->assertOk()->assertSee('Вернуть');

        // Письмо закрыли раньше, а шаг остался «ответили» — читается снова, и «Прочитано» отпускает шаг.
        $deal->fresh()->offer->position(Track::Sale)->update(['waits_for' => 'us', 'payload' => ['letter_at' => now()->subDay()->toIso8601String(), 'reply_at' => now()->toIso8601String()]]);
        $this->actingAs($this->admin)->get($card(''))->assertOk()->assertDontSee('Вернуть');
        $this->actingAs($this->admin)->post($card('/read'))->assertRedirect();
        $this->assertNotSame('replied', $deal->fresh()->offer->position(Track::Sale)->letterStatus());
    }

    /** Шаг отпускает только последний ответ: прочитали прежнее письмо — новое без разбора остаётся задачей и лентой. */
    public function test_reading_old_letter_keeps_newer_one(): void
    {
        $deal = $this->deal();
        app(EnterStage::class)($deal->offer->fresh(), $this->stage($deal, 'Документы поставщику'));
        $old = $this->letter($deal, 'Из залога вывели');
        $old->forceFill(['date_at' => now()->subHour()])->save();
        $new = $this->letter($deal, 'Спасибо, приняли', review: false);
        Message::query()->update(['parse_state' => 'parsed']);
        $deal->fresh()->offer->position(Track::Sale)->update(['waits_for' => 'us', 'payload' => ['letter_at' => now()->subDay()->toIso8601String(), 'reply_at' => now()->toIso8601String()]]);
        $status = fn () => $deal->fresh()->offer->position(Track::Sale)->letterStatus();
        $all = fn () => $this->actingAs($this->admin)->post(self::CRM.'/tasks/letters/read', ['letters' => [$old->id]])->assertRedirect();
        $all();
        $all();
        $this->assertSame('replied', $status(), 'новое письмо не читали');
        $this->sync();
        $this->assertSame([$new->id], \App\Offers\ReadLetters::letters(collect([$this->task($deal)]))->pluck('1.id')->all());
        // В окне машины «Прочитано» у письма без разбора — тоже отпускает шаг.
        $this->actingAs($this->admin)->post(self::CRM.'/work/deals/'.$deal->id.'/reviews/done?read=1&message='.$new->id)->assertRedirect();
        $this->assertNotSame('replied', $status());
    }

    /** Карточки ниже первых грузятся своим адресом: пересылка сотрудника без разбора — тоже. «Ч.2» — вместе с текстом письма. */
    public function test_reading_feed_cards_load_on_their_own(): void
    {
        $deal = $this->deal();
        $this->admin->forceFill(['email' => 'katya@mail.ru'])->save();
        app(EnterStage::class)($deal->offer->fresh(), $this->stage($deal, 'Документы поставщику'));
        $deal->fresh()->offer->position(Track::Sale)->update(['waits_for' => 'us', 'payload' => ['letter_at' => now()->subDay()->toIso8601String(), 'reply_at' => now()->toIso8601String()]]);
        $first = $this->letter($deal, 'Добрый день, акт прикладываю', review: false);
        $second = $this->letter($deal, 'Добрый день, акт прикладываю', review: false);
        $second->forceFill(['from_email' => 'katya@mail.ru', 'parsed' => ['fields' => ['sender' => ['value' => 'expert@sovcomins.ru']]], 'date_at' => now()->addMinute()])->save();
        Message::query()->update(['parse_state' => 'parsed']);
        $this->sync();
        $cars = \App\Offers\ReadLetters::of(collect([$this->task($deal)]));
        $this->assertCount(1, $cars);
        $this->actingAs($this->admin);
        $html = view('tasks.letters', ['whose' => $this->admin->id, 'cars' => collect(range(1, 5))->map(fn () => $cars[0])])->render();
        $this->assertSame(1, preg_match('#loading="lazy" src="([^"]+)"#', $html, $m));
        $this->actingAs($this->admin)->get(self::CRM.$m[1])->assertOk()->assertSee('car-pill', false)->assertDontSee('Вернуть');

        $second->forceFill(['from_email' => $first->from_email, 'parsed' => null])->save();
        $card = \App\Offers\ReadLetters::card($deal->offer->fresh(), collect([$second->fresh()]), $this->admin);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $card['open']);
    }

    /** Без раздела «Почта» переписка закрыта: в карточке письмо и наше рядом, парковка и прочие письма — нет. */
    public function test_reading_feed_without_mail_access(): void
    {
        $deal = $this->deal();
        $far = $this->letter($deal, 'Давнее письмо поставщика', review: false);
        $far->forceFill(['date_at' => now()->subDays(5)])->save();
        $ours = $this->letter($deal, 'Подскажите, залог сняли?', review: false);
        $ours->forceFill(['direction' => 'out', 'from_email' => 'deal@xcar.ru', 'date_at' => now()->subDay()])->save();
        $read = $this->letter($deal, 'Из залога вывели');
        $moder = User::create(['name' => 'Без почты', 'phone' => '79000000009', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $ids = fn (User $u) => \App\Offers\ReadLetters::card($deal->offer->fresh(), collect([$read]), $u)['messages']->pluck('id')->all();
        $this->assertSame([$ours->id, $read->id], $ids($moder));
        $this->assertSame([$far->id, $ours->id, $read->id], $ids($this->admin));
    }

    /** Ветку увели от машины — письмо с её сделки снимается, задача не висит. */
    public function test_unlinked_thread_leaves_the_deal(): void
    {
        $deal = $this->deal();
        $letter = $this->letter($deal, 'Из залога вывели');
        $letter->thread->update(['offer_id' => null, 'unlinked_at' => now()]);
        $this->assertFalse(ReplyReview::where('message_id', $letter->id)->exists());
        $this->sync();
        $this->assertNull($this->task($deal));
    }

    /** Переоценка в задаче — суммами и в какую сторону: по «Решить по переоценке» снижение на миллион не видно. */
    public function test_reprice_task_names_the_price(): void
    {
        $deal = $this->deal();
        $title = function (int $price) use ($deal): string {
            \App\Offers\Actions\DetectReprice::open($deal->offer->fresh(), $price, 'manual');
            $this->sync();

            return str_replace("\u{00A0}", ' ', (string) $this->task($deal)?->title);
        };
        $this->assertSame('Поставщик снизил цену: 944 000 → 800 000 ₽', $title(800000));
        $this->assertSame('Поставщик поднял цену: 944 000 → 990 000 ₽', $title(990000));
        $this->assertSame('решить по переоценке', $deal->fresh()->offer->position(Track::Sale)->status()['text'], 'в строке списка — коротко');
    }

    /** Сами закрываются только старые письма без просьб по вывезенным машинам. */
    public function test_old_letters_close_themselves(): void
    {
        $deal = $this->deal();
        $deal->forceFill(['created_at' => now()->subDays(60)])->save();
        $old = fn (string $text, int $days = 20) => tap($this->letter($deal, $text), fn (Message $m) => $m->forceFill(['date_at' => now()->subDays($days)])->save());
        [$read, $asks, $fresh, $asked] = [$old('Из залога вывели'), $old('Когда планируете вывоз?'), $old('Должны снять в ближайшие дни', 3), $old('Коллеги, абандон прикладываю')];
        ReplyReview::where('message_id', $asked->id)->update(['asked_at' => now()->subDays(15)]);
        $close = app(\App\Offers\Actions\CloseOldLetters::class);
        $this->assertSame(0, $close(), 'машину не забрали');

        $car = $deal->offer->car_id;
        $t = Transport::where('car_id', $car)->latest('id')->first() ?? Transport::create(['car_id' => $car, 'origin' => 'sale', 'kind' => 'pickup', 'state' => 'new']);
        $t->forceFill(['state' => 'delivered', 'picked_at' => now()->subDays(18)])->saveQuietly();
        $this->assertSame(1, $close());
        $state = fn (Message $m) => ReplyReview::where('message_id', $m->id)->value('state');
        $this->assertSame(['done', 'pending', 'pending', 'pending'], array_map($state, [$read, $asks, $fresh, $asked]));
    }

    private function answer(Deal $deal, Message $letter, string $text, array $files = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->post(self::CRM.'/offers/'.$deal->offer->number.'/letters/'.$letter->id.'/answer', ['letter' => $letter->id, 'reply_text' => $text, 'files' => $files]);
    }

    private function sent(Message $m): void
    {
        $m->forceFill(['send_state' => SendState::Sent, 'sent_at' => now()])->save();
        MessageSent::dispatch($m->fresh());
    }

    private function task(Deal $deal): ?Task
    {
        return Task::open()->staff()->where('offer_id', $deal->offer_id)->first();
    }

    private function sync(): void
    {
        TabIndex::rebuild();
        Sync::full(true);
    }

    private function window(Deal $deal): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->get(self::CRM.'/?view=staff&peek='.$deal->offer->number, ['Turbo-Frame' => 'detail']);
    }

    private function stage(Deal $deal, string $name): Stage
    {
        return Stage::where('workflow_id', $deal->offer->vendor->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
    }

    private function letter(Deal $deal, string $text, bool $review = true): Message
    {
        $account = DB::table('mail_accounts')->where('slug', 'deal')->value('id') ?? DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => 'Убыток', 'offer_id' => $deal->offer_id, 'last_message_at' => now()]);
        $m = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'expert@sovcomins.ru', 'message_id' => uniqid().'@sovcomins.ru',
            'date_at' => now(), 'subject' => 'RE: Убыток', 'text_body' => $text]);
        $m->addresses()->create(['kind' => 'from', 'email' => 'expert@sovcomins.ru', 'position' => 0]);
        $review && ReplyReview::create(['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'message_id' => $m->id, 'state' => ReplyReview::PENDING]);

        return $m->fresh();
    }

    private function deal(): Deal
    {
        Storage::fake('private');
        Notification::fake();
        Bus::fake([SendMessage::class]);
        config(['xcar.mercure.hub' => '']);
        Sync::$silent = true;
        $this->app['db']->extend('pgsql_async', fn () => $this->app['db']->connection('pgsql'));
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        DB::table('task_owners')->update(['user_ids' => json_encode([$this->admin->id])]);
        $this->manager = User::create(['name' => 'Роман Корабельников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'supplier_vat' => 5, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->car->update(['vin' => 'LZZ7CCWD8PC593777', 'year' => 2023, 'pts' => '164302109662152', 'color' => 'Белый']);
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer->fresh(), Stage::where('workflow_id', $vendor->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1050000), $this->admin, 30000, scheme: DealScheme::Prime);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => '+7 900 555-44-33'], 'buyer' => ['kind' => 'person',
            'name' => 'Корабельников Роман', 'birth_at' => '1985-05-05', 'passport' => '11 11 111111', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-10-10', 'reg_address' => 'г. Москва']], $this->admin);
        $this->passportFor($deal->fresh()->contract->buyer);

        return $deal->fresh(['offer']);
    }
}

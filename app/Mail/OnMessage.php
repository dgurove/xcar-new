<?php

namespace App\Mail;

use App\Live\Publisher;
use App\Live\Topics;
use App\Mail\Actions\LinkThread;
use App\Mail\Actions\MarkThreadRead;
use App\Mail\Actions\ReadEarlier;
use App\Mail\Actions\SettleServiceLetter;
use App\Mail\Chains\ChainBuilder;
use App\Mail\Events\MessageFailed;
use App\Mail\Events\MessageParsed;
use App\Mail\Events\MessageSent;
use App\Mail\Extraction\Intent;
use App\Mail\Extraction\ParkExtractor;
use App\Mail\Reading\ReadLetter;
use App\Notifications\Notify;
use App\Notifications\ParkNotice;
use App\Offers\Actions\DetectReprice;
use App\Offers\Actions\FillFromLetter;
use App\Offers\Actions\ReviveClosed;
use App\Offers\Actions\SettleExtraAsk;
use App\Offers\SupplierLetterWait;
use App\Offers\Actions\ShowInGallery;
use App\Offers\Events\InsurerReplied;
use App\Offers\InsurerReplies;
use App\Offers\Listeners\OnInsurerReply;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Park\Actions\AcceptByLetters;
use App\Park\Actions\InspectByLetter;
use App\Park\Actions\MarkSold;
use App\Park\Actions\ReleaseByLetters;
use App\Park\Actions\ReportByLetters;
use App\Park\Actions\StoreByLetters;
use App\Park\City;
use App\Park\Events\LetterArrived;
use App\Park\EventType;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Notifications\SupplierMailNotice;
use App\Offers\ReplyKind;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Письмо разобрано: привязать к офферу, иначе — вычитать кандидата; и сказать админке. */
final class OnMessage
{
    public function __construct(private LinkThread $link, private Publisher $publish, private MarkSold $sold, private ChainBuilder $chains, private ReadLetter $reader, private StoreByLetters $store) {}

    public function subscribe(Dispatcher $events): array
    {
        return [MessageParsed::class => 'parsed', MessageSent::class => 'sent', MessageFailed::class => 'failed'];
    }

    /** Разбор письма и его следствия — служебная работа: в запросе управляющего с городом без областей (`City::unscoped`). */
    public function parsed(MessageParsed $e): void
    {
        City::unscoped(fn () => $this->onParsed($e));
    }

    private function onParsed(MessageParsed $e): void
    {
        $message = $e->message;
        if (! $message->isRead()) {
            $this->reader->apply($message);
        }
        $linked = $this->link->auto($message);
        $thread = $message->thread;
        // Номера сотрудников поставщика — в реестр до того, как письмо что-то впишет в машину (`SupplierPhones`, 03.12.2026).
        try {
            $car = $linked instanceof Offer ? $linked->car_id : ($thread?->offer?->car_id ?? $thread?->vehicle?->car_id);
            \App\Offers\SupplierPhones::learn($message, $car ? (int) $car : null);
        } catch (Throwable $err) {
            Log::warning('supplier-phones: '.$err->getMessage(), ['message' => $message->id]);
        }
        // Ветка уже привязана — это переписка по машине, а не новая: в цепочки «Из писем» не идёт.
        // Иначе письмо (и наше тоже: ответ с актом двигает этап) — в цепочку по номерам и ветке.
        if (! $linked && ! $thread?->offer_id && ! $thread?->vehicle_id && ($candidate = $this->chains->attach($message, quiet: $e->quiet))) {
            // Мы уже писали вендору, что приняли: ТС заводится сама, цепочка уходит из «Из писем». Заявку на приём или
            // эвакуацию по новой цепочке завела сама цепочка (`ChainBuilder::attach` → `AutoRequest`).
            ($this->store)($candidate);
        }
        if ($e->quiet) {
            return; // история ящика: в базу легло, людей не дёргаем
        }
        // Рассылка, вход в почту, отказ сервера на уведомление — ветка без дела сама в архив, нужное — владельцу.
        app(SettleServiceLetter::class)($message->fresh(['account', 'thread']));
        // Письмо по заведённому предложению дописывает пустое: контакт, у черновика — машину, цену, документы.
        if ($offer = $linked instanceof Offer ? $linked : $thread?->offer) {
            // Новое письмо вендора по черновику в галерее — окно закрывается (привязку новой ветки ловит LinkThread).
            ShowInGallery::onLetter($offer);
            // Новое письмо поставщика по машине из «Без подтверждений» — снова в работу, в «Без продажной цены» (18.11.2026).
            ReviveClosed::onLetter($offer, $message);
            try {
                app(FillFromLetter::class)($offer, $message);
                // «Новая стоимость – 433 200 руб.» по машине с закупочной — переоценка на решение админа, сама цена не меняется.
                app(DetectReprice::class)($offer->refresh(), $message);
                // «Сделка НДС не облагается», «Без НДС.» / «C НДС.» — НДС поставщика для счёта за ТС (`SupplierVat`, 20.11.2026).
                \App\Offers\SupplierVat::onLetter($offer->refresh(), $message);
                // Сделка ждала письма поставщика (Т-Страхование) — VIN уже в машине, ход наш: «Спросить менеджера» (`SupplierLetterWait`).
                SupplierLetterWait::mark($offer->refresh());
            } catch (Throwable $e) {
                Log::warning('fill-from-letter: '.$e->getMessage(), ['offer' => $offer->id, 'message' => $message->id]);
            }
            // Письмо поставщика о вывозе («готовы к передаче», «ждёт звонка») — дело логистики (01.12.2026, `Logistics\PickupMail`).
            MessageStep::once($message, 'pickup-mail', fn () => \App\Logistics\PickupMail::onLetter($offer, $message));
            // Ответ поставщика после напоминания — в статистику «Напоминаний поставщикам» (01.12.2026, `Offers\SupplierNudge`).
            \App\Offers\SupplierNudge::answered($offer, $message);
            // Первый ответ поставщика по машине — доп. просьба получила ответ (18.11.2026, `Offers\ExtraAsk`): автоответ «отсутствую» — нет.
            if ($message->account->scope === Scope::Offers && $message->isFromVendor() && ! $message->isAutomatic()) {
                app(SettleExtraAsk::class)->answered($offer, $message);
            }
            // Ответ страховой по идущей сделке на ящик, который пишет (deal@): история, файлы, ход шага письма — наш.
            $deal = $offer->deal;
            if ($deal && $message->account->scope === Scope::Offers && $message->account->reply_account_id === null
                && $message->date_at?->gte($deal->created_at) && InsurerReplies::counts($message)
                && ! $offer->events()->where('type', OfferEventType::InsurerReplied)->where('payload->letter', $message->id)->exists()) {
                InsurerReplied::dispatch($deal, $message);
            } elseif ($deal && $message->account->scope === Scope::Offers && $message->direction === Direction::In
                && $message->isFromVendor() && ! $message->isAutomatic()) {
                OnInsurerReply::mark($deal, $message);
            }
            // Менеджеру — ничего: письмо ждёт админа в «Разобрать ответ» (03.11.2026, `Actions\Disclose`).
            if ($deal) {
                OnInsurerReply::queue($deal, $message);
            }
        }
        // Шаги, которые повторять нельзя, — по разу на письмо (`MessageStep`): письмо, чей разбор убили посреди, дообрабатывается заново.
        MessageStep::once($message, 'supplier-notice', fn () => $this->toStaff($message, $linked instanceof Offer ? $linked : $thread?->offer));
        $topic = $message->account->scope === Scope::Park ? Topics::PARK : Topics::STAFF;
        $base = $message->account->scope === Scope::Park ? '/mail' : '/work/mail';
        // «Заявки» — тоже: заявку из письма могла только что завести почта (`AutoRequest`), её строка входит силуэтом.
        // Корень: у парковки — свой экран, в CRM список предложений — `/offers`.
        $paths = [$base, "{$base}/{$message->thread_id}", '/offers/from-mail', '/requests/from-mail', '/requests', $topic === Topics::PARK ? '/' : '/offers'];
        // Письмо по привязанной ТС — в её ленту и сотруднику, который ею занят.
        $vehicle = $linked instanceof Vehicle ? $linked : $thread?->vehicle;
        // Наше письмо о выдаче, отправленное не из приложения (ящик в почтовой программе), — так же выдаёт.
        if ($vehicle && $message->account->scope === Scope::Park && $message->intent === Intent::Released->value && $message->isOurs()) {
            // Ждущую ТС — принять днём заявки и выдать (`AcceptByLetters`), стоящую — выдать.
            app(AcceptByLetters::class)($vehicle) ?? app(ReleaseByLetters::class)($vehicle->refresh());
        }
        // Наш отчёт о приёме из почтовой программы: ждущая ТС принята с этого дня, шаг «Отчёт вендору» сделан.
        if ($vehicle && $message->account->scope === Scope::Park && $message->intent === Intent::Accepted->value && $message->isOurs()) {
            app(AcceptByLetters::class)($vehicle);
            app(ReportByLetters::class)($vehicle->refresh());
        }
        if ($vehicle && $message->direction === Direction::In) {
            MessageStep::once($message, 'park-history', fn () => $vehicle->log(EventType::Letter, null, ['from' => $message->from_name ?: $message->from_email, 'subject' => $message->subject, 'thread' => $message->thread_id, 'message' => $message->id, 'intent' => $message->intent]));
            // «Продано, заберёт такой-то» по ТС на стоянке — дата продажи и покупатель из письма, заявка на выдачу.
            if ($vehicle->state === VehicleState::Stored && ! $vehicle->sold_at && $message->intent === Intent::Sold->value
                && ($sold = ParkExtractor::soldNotice($message->subject, $message->ownText()))) {
                ($this->sold)($vehicle, null, $message->date_at ?? now(), $sold['name'], $sold['phone'], $message, $sold['free_until']);
            } elseif (! Intent::silent($message->intent)) {
                MessageStep::once($message, 'park-notice', fn () => LetterArrived::dispatch($vehicle, $message));
                // Запрос осмотра стоящей ТС — заявка «Осмотр» (13.11.2026, вкладка в «Заявках»).
                if ($message->account->scope === Scope::Park && $message->intent === Intent::Inspect->value) {
                    app(InspectByLetter::class)($vehicle, $message);
                }
                // Страховая продала машину, по которой у нас живой пропуск сделки (18.10.2026): продажу сделки письмо не
                // перетирает — но людям решать, кому отдавать: парковке громко (управляющим и администраторам), в CRM — строкой
                // в истории предложения.
                if ($message->intent === Intent::Sold->value && ($pass = $vehicle->dealPass())) {
                    MessageStep::once($message, 'sold-deal', function () use ($vehicle, $message, $pass) {
                        // Оплату поставщик уже подтвердил (`prepaid_at`) — «реализовано» и есть наша продажа (13.11.2026, Альфа по X6
                        // № 2610041185: подписали в 13:00, в 13:20 «Данное ТС реализовано, покупатель сегодня планирует вывоз»):
                        // не конфликт — строкой в истории, выдача по пропуску сделки.
                        $deal = $vehicle->offer?->deal;
                        if ($deal?->isActive() && $deal->prepaid_at) {
                            $vehicle->offer->log(OfferEventType::Note, null, ['text' => 'Поставщик: ТС реализовано, выдача по пропуску — '.$pass->name]);
                            // «Реализовано» — договор у поставщика подписан (25.11.2026: четыре сделки Альфы висели на «Время подписания» и
                            // «Запись на подписание» после такого письма): шаги подписания проходятся, как «Договор подписан за менеджера».
                            \App\Offers\Actions\MarkContractSigned::byLetter($deal, $message);
                        } else {
                            Notification::send(
                                app(Notify::class)->parkManagersOf($vehicle->city_id)
                                    ->merge(User::withRole(Role::ParkAdmin)->whereNotNull('approved_at')->get())->unique('id'),
                                ParkNotice::insurerSoldDeal($vehicle, $pass));
                            $vehicle->offer?->log(OfferEventType::Note, null, ['text' => 'Страховая прислала «продано» по ТС, а по нашей сделке ждём '.$pass->name.': сверить, кому выдавать']);
                        }
                    });
                }
            }
            $paths[] = "/cars/{$vehicle->id}";
        }
        $this->publish->refresh($topic, $paths, here: Publisher::hostOf($topic));
        if ($message->direction === Direction::In && ! $message->is_seen) {
            $this->publish->toast($topic, ($message->from_name ?: $message->from_email).': '.($message->subject ?: 'без темы'), "{$base}/{$message->thread_id}");
            $this->publish->badges($topic);
        }
    }

    /**
     * Письмо поставщика — админам в ленту, пушем и в Telegram (`SupplierMailNotice`, 18.11.2026; до того — только Telegram
     * владельцу и админам мимо ленты и настроек). Каждое письмо по машине в идущей сделке, на любой ящик и пересылкой, и, как
     * было, любое письмо вендора с галкой `letters_to_telegram` на ящик, который пишет (deal@). Автоответ и недоставка — нет.
     * Счёт и «договор готов» по сделке уходят своим громким (`OnInsurerReply::queue`) — второй раз не шлём.
     */
    private function toStaff(Message $message, ?Offer $offer): void
    {
        if (! $message->isFromVendor() || $message->account->scope !== Scope::Offers || $message->isAutomatic()) {
            return;
        }
        $vendor = $message->thread?->vendor ?? $offer?->vendor ?? Vendor::find($message->field('vendor_id'));
        $deal = $offer?->deal;
        $onDeal = $deal?->isActive() && ! $message->date_at?->lt($deal->created_at);
        $flagged = $vendor?->letters_to_telegram && $message->account->reply_account_id === null;
        if (! $vendor || (! $onDeal && ! $flagged)) {
            return;
        }
        if ($onDeal && $deal->buyer_id && in_array(ReplyKind::of($message), [ReplyKind::Invoice, ReplyKind::ContractReady], true)) {
            return;
        }
        // Тем, кто ведёт сделки и видит почту CRM (24.11.2026 — и модераторам с галкой «Почта»).
        Notification::send(Notify::dealStaff()->filter->canCrmMail(), new SupplierMailNotice($message, $vendor, $offer));
    }

    /** Не ушло — открытая ветка (и окно писем на любой странице) показывает «Не ушло» с «Отправить снова», а не вечное «Отправляется». */
    public function failed(MessageFailed $e): void
    {
        $park = $e->message->account?->scope === Scope::Park;
        $this->publish->refresh($park ? Topics::PARK : Topics::STAFF, [($park ? '/mail/' : '/work/mail/').$e->message->thread_id]);
    }

    public function sent(MessageSent $e): void
    {
        City::unscoped(fn () => $this->onSent($e));
    }

    private function onSent(MessageSent $e): void
    {
        $park = $e->message->account->scope === Scope::Park;
        // Наше письмо из приложения: прочитать и, если ветка не за ТС, положить в цепочку (этап «принята» / «выдана»).
        $message = $e->message->fresh(['account', 'thread', 'attachments']);
        $this->reader->apply($message);
        // Ответили — ветка обработана: входящие прочитаны.
        if ($message->thread) {
            app(MarkThreadRead::class)($message->thread);
        }
        // Наше письмо — вся цепочка до него прочитана, во всех её ветках и ящиках (ответ с deal@ на письмо в offer@ — другая
        // ветка), `ReadEarlier::chain`.
        app(ReadEarlier::class)->chain($message);
        // Ответили в ветку, где ждало письмо поставщика о вывозе, — дело «Поставщик написал» гаснет.
        \App\Logistics\PickupMail::answered($message);
        if ($park && ! $message->thread?->vehicle_id && ! $message->thread?->offer_id && ($candidate = $this->chains->attach($message, quiet: true))) {
            // Это письмо и есть «приняли, отчёт отправлен» — дальше ТС заводится сама.
            ($this->store)($candidate);
        }
        // Наше «подписанный АПП» по стоящей ТС — выдана с этого дня.
        if ($park && $message->thread?->vehicle && $message->intent === Intent::Released->value) {
            app(AcceptByLetters::class)($message->thread->vehicle) ?? app(ReleaseByLetters::class)($message->thread->vehicle->refresh());
        }
        // Наше «принята» не окном шага (ответ в ветке): ждущая ТС принята, отчёт о приёме тоже сделан.
        if ($park && $message->thread?->vehicle && $message->intent === Intent::Accepted->value) {
            app(AcceptByLetters::class)($message->thread->vehicle);
            app(ReportByLetters::class)($message->thread->vehicle->refresh());
        }
        $this->publish->refresh($park ? Topics::PARK : Topics::STAFF, [($park ? '/mail/' : '/work/mail/').$e->message->thread_id]);
    }
}

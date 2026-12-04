<?php

namespace App\Chats;

use App\Offers\Deal;
use App\Offers\Offer;
use App\Search\Term;
use App\Support\DealSheet;
use App\Support\FastAttributes;
use App\Support\Linkify;
use App\Support\Surface;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Чат по предложению (пара оффер + участник) или обращение с сайта (без предложения; у гостя — по токену).
 * Вторая сторона — сотрудники площадки, а с manager_id — второй человек пары: менеджер, с которым говорит его покупатель,
 * или собеседник лички (`Chats\Direct`, 22.11.2026: без машины, сотрудник ↔ сотрудник или менеджер): тогда счётчик
 * unread_for_staff и AuthorKind::Staff означают «вторая сторона», сотрудники площадки в чате не участвуют.
 */
#[Fillable(['offer_id', 'user_id', 'manager_id', 'guest_name', 'guest_email', 'guest_token', 'messages_count', 'unread_for_user', 'unread_for_staff', 'read_seq_user', 'read_seq_staff', 'last_message_at'])]
class Chat extends Model
{
    use FastAttributes;

    /** Как площадка называется собеседнику — в списке, баре чата, тосте и пуше. */
    public const PLATFORM = 'Администрация XCAR';

    /**
     * Раздел «Чаты» сайта (18.11.2026, владелец: чаты — свой таб по центру). Прежние `/account/chats` и `/deals/chats`
     * отвечают 301 (`Support\Paths::MOVED`). Адрес — только отсюда: буквального `/chats/…` в ссылках нет.
     */
    public const ROOT = '/chats';

    /** Адрес списка чатов или экрана чата на сайте. */
    public static function path(int|string|null $chat = null): string
    {
        return $chat === null ? self::ROOT : self::ROOT.'/'.$chat;
    }

    /** «Написать» по предложению: чат есть — его экран, нет — пустой экран с плашкой ТС (`Cabinet\ChatController::offer`). */
    public static function offerPath(int|string $number): string
    {
        return self::ROOT.'/offer/'.$number;
    }

    /**
     * Тема уведомлений о чате (карточки, строки ленты, «прочитано»). Это ключ, а не адрес: лежит в
     * `notifications.data->subject` у старых строк, поэтому с переездом раздела не менялась.
     */
    public static function subject(int|string $chat): string
    {
        return '/account/chats/'.$chat;
    }

    /** Токен гостя открытым текстом — только сразу после создания, для cookie. */
    public ?string $plainToken = null;

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('seq');
    }

    /** Для строки списка: последнее сообщение (текст, автор, удалено) подзапросами, без второй выборки. */
    /**
     * Лупа чатов — одна на CRM и кабинет: собеседник и менеджер (`User::search`: имя, логин, почта, телефон), гость по
     * имени, ТС (`Offer::search`, в CRM ещё номер убытка).
     */
    public function scopeSearch(Builder $q, string|Term $term, bool $crm = false): Builder
    {
        $t = Term::of($term);
        if ($t->blank()) {
            return $q;
        }
        $person = fn ($u) => $u->search($t->raw);

        return $q->where(fn ($w) => $w->whereHas('user', $person)->orWhereHas('manager', $person)
            ->orWhere('chats.guest_name', 'ilike', Term::like($t->raw))
            ->orWhereHas('offer', fn ($o) => $o->search($t, crm: $crm)));
    }

    public function scopeWithLast(Builder $query): Builder
    {
        // Последнее живое: удалённое в превью не попадает ни у кого (17.11.2026, у собеседника его нет вовсе).
        $last = fn (string $column) => Message::select($column)->whereColumn('chat_id', 'chats.id')->whereNull('deleted_at')->orderByDesc('seq')->limit(1);
        // Есть ли у последнего сообщения не-картинка — чтобы превью говорило «Файл», а не «Фото».
        $doc = File::selectRaw('1')->whereIn('message_id', $last('id'))->where('mime', 'not like', 'image/%')->limit(1);

        return $query->with(['offer', 'offer.media', 'offer.vendor', 'user', 'manager', ...User::withAvatar('user.media'), ...User::withAvatar('manager.media')])
            ->addSelect(['*', 'last_text' => $last('text'), 'last_author_id' => $last('author_id'), 'last_deleted_at' => $last('deleted_at'), 'last_doc' => $doc]);
    }

    /** Чат площадки с участником по машине, где уже есть переписка (пустой — заведён и брошен, не строка). */
    public function scopePlatformWith(Builder $query, Offer|int $offer, User|int $user): Builder
    {
        return $query->where('offer_id', $offer instanceof Offer ? $offer->id : $offer)->where('user_id', $user instanceof User ? $user->id : $user)
            ->whereNull('manager_id')->where('messages_count', '>', 0);
    }

    /** Чаты площадки по машине — по менеджеру: строки подтверждений, резерва и интереса берут свой отсюда (`x-offer.chat-button`). */
    public static function byManager(Offer $offer): Collection
    {
        return self::where('offer_id', $offer->id)->whereNull('manager_id')->where('messages_count', '>', 0)->get()->keyBy('user_id');
    }

    /** Превью последнего сообщения в строке списка; me — чтобы своё начиналось с «Вы:». */
    public function lastPreview(?User $me): string
    {
        if ($this->last_deleted_at) {
            return 'Сообщение удалено';
        }
        $text = $this->last_text ? Str::limit(Linkify::plain($this->last_text), 90) : ($this->last_doc ? 'Файл' : 'Фото');

        return ($me && $this->last_author_id === $me->id ? 'Вы: ' : '').$text;
    }

    public function isEnquiry(): bool
    {
        return $this->offer_id === null;
    }

    /** Личка двух людей без машины (`Chats\Direct`); переписка покупателя со своим менеджером — она же. */
    public function isDirect(): bool
    {
        return $this->offer_id === null && $this->manager_id !== null;
    }

    /** Человек — одна из сторон пары (участник или вторая сторона по `manager_id`), а не сотрудник площадки или читатель. */
    public function hasParty(?User $user): bool
    {
        return $user !== null && ($user->id === $this->user_id || ($this->manager_id !== null && $user->id === $this->manager_id));
    }

    /** Собеседник читающего: второй стороне — участник, участнику — менеджер пары (у чата площадки — никто, это XCAR). */
    public function otherFor(?User $user): ?User
    {
        return $this->isCounterpart($user) ? $this->user : $this->manager;
    }

    /** Экран лички с человеком на этом хосте: есть — откроется она, нет — пустой экран, первое сообщение её заведёт. */
    public static function directPath(int|string $userId): string
    {
        return self::base().'/with/'.$userId;
    }

    /**
     * Вид чатов CRM — сотрудник, что отвечает за площадку (`canEditDeals`): в CRM всегда, в XCAR Chat (20.11.2026) — по
     * человеку, а не по хосту: одно приложение на всех, каждому — привычный вид. Им решают список (`Chat\ChatController`),
     * шапка экрана, кнопки шага и «за менеджера» (`x-chat.screen`, `box`, `doc-pick`).
     */
    public static function staffView(?User $user = null): bool
    {
        $surface = Surface::current();

        return $surface === Surface::Crm
            || ($surface === Surface::Chat && (bool) ($user ?? auth()->user())?->canEditDeals());
    }

    /**
     * Адрес машины или сделки из чата. Везде — путь этого хоста; в XCAR Chat (20.11.2026) — страница приложения человека
     * (сотруднику — CRM, остальным — сайт) для шторки поверх чата (`x-ui.deal-sheet`, атрибуты — `sheetAttrs`).
     */
    public static function carHref(Offer $offer, ?User $user = null, ?string $sitePath = null): string
    {
        $app = Surface::current() === Surface::Chat;
        $user ??= auth()->user();
        if (Surface::inCrm() || ($app && self::staffView($user))) {
            return $app ? Surface::Crm->url('/offers/'.$offer->number) : ($sitePath ?? '/offers/'.$offer->number);
        }
        // Менеджеру плашка ТС ведёт в его сделку по машине, если есть (05.12.2026, владелец: на сайте вела в предложение —
        // `Deal::forManager`); в XCAR Chat — полным адресом сайта для шторки.
        $path = $sitePath ?? Deal::forManager($offer, $user)?->href() ?? '/offers/'.$offer->number;

        return ! $app || str_starts_with($path, 'http') ? $path : Surface::Site->url($path);
    }

    /** Атрибуты ссылки, что открывает шторку сделки в XCAR Chat; на других хостах — ничего (`Support\DealSheet`). */
    public static function sheetAttrs(Offer $offer): string
    {
        return Surface::current() === Surface::Chat ? DealSheet::attrs() : '';
    }

    /** Корень экрана чатов на этом хосте: в CRM — «Чаты» работы, на сайте и в XCAR Chat — `/chats`. */
    public static function base(): string
    {
        return Surface::inCrm() ? '/work/chats' : self::ROOT;
    }

    /** Чат покупателя со своим менеджером, а не с площадкой. */
    public function isBuyerChat(): bool
    {
        return $this->manager_id !== null;
    }

    /**
     * Вторая сторона чата: менеджер покупателя или сотрудник площадки, что ведёт сделки, — админ и модератор (17.11.2026, владелец:
     * модераторам вся работа со сделками, и чат с менеджером тоже). Одна дверь для счётчиков, «моих» сообщений и доступа.
     */
    public function isCounterpart(?User $user): bool
    {
        // Свой чат с площадкой у модератора или админа, который ещё и менеджер, — он в нём участник, а не вторая сторона
        // (ревью 17.11.2026: иначе свои сообщения и прочитанное считались бы за площадку).
        return $user !== null && ($this->manager_id ? $user->id === $this->manager_id : $user->id !== $this->user_id && $user->canEditDeals());
    }

    /** Имя собеседника для второй стороны. */
    public function displayName(): string
    {
        return $this->user?->name ?? $this->guest_name ?? 'Гость';
    }

    /** Кто на другом конце для читающего: участнику — менеджер или XCAR, второй стороне — участник. */
    public function counterpartName(?User $for): string
    {
        return $this->isCounterpart($for) ? $this->displayName() : ($this->manager?->shortName() ?? self::PLATFORM);
    }

    /** До какого номера дочитала другая сторона — для галочек на своих сообщениях читающего. */
    public function readSeqOf(?User $for): int
    {
        return (int) ($this->isCounterpart($for) ? $this->read_seq_user : $this->read_seq_staff);
    }

    /** Непрочитанное читающего: до какого номера дочитал он сам. */
    public function myReadSeq(?User $for): int
    {
        return (int) ($this->isCounterpart($for) ? $this->read_seq_staff : $this->read_seq_user);
    }

    /** Писать может участник, вторая сторона или гость с токеном; сотрудник в чужом чате — только читать. */
    public function canPost(?User $user, ?string $token = null): bool
    {
        if ($user && ($user->id === $this->user_id || $this->isCounterpart($user))) {
            return true;
        }

        return $this->guestAllows($token);
    }

    /**
     * Читать может участник, вторая сторона, сотрудник или гость с токеном из cookie;
     * постороннему — 404, а не 403, чтобы перебором не узнать, какие чаты есть.
     */
    public function allows(?User $user, ?string $token = null): bool
    {
        // Админ читает любой чат — и переписку покупателя с менеджером тоже, но не пишет в неё (canPost).
        if ($user && ($user->id === $this->user_id || $this->isCounterpart($user) || $user->isAdmin())) {
            return true;
        }

        return $this->guestAllows($token);
    }

    private function guestAllows(?string $token): bool
    {
        return $token !== null && $this->guest_token !== null && hash_equals($this->guest_token, hash('sha256', $token));
    }
}

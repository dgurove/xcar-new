<?php

namespace App\Http\Cabinet;

use App\Live\Publisher;
use App\Live\Topics;
use App\Notifications\Categories;
use App\Notifications\Delivery;
use App\Notifications\NoticeFaces;
use App\Notifications\NoticeLink;
use App\Notifications\TasksView;
use App\Notifications\TelegramChannel;
use App\Notifications\TestNotice;
use App\Push\Subscription;
use App\Push\WebPushChannel;
use App\Support\Plural;
use App\Support\Surface;
use App\Users\Impersonation;
use App\Users\SecurityLetter;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class NotificationController
{
    public function index(Request $request)
    {
        // Фильтр (18.11.2026): «Ждут нас» — важные (`data.important`, у строк с 18.11), «Непрочитанные».
        $show = in_array($request->query('show'), ['ours', 'unread'], true) ? $request->query('show') : 'all';
        // Пуш XCAR Tasks открыл ленту со шторкой своего уведомления (`?notice=`, `DealSheet::requested`) — оно прочитано.
        if (TasksView::here() && is_string($id = $request->query('notice')) && Str::isUuid($id) && ! Impersonation::active()
            && ($item = $request->user()->unreadNotifications()->whereKey($id)->first())) {
            $item->markAsRead();
            app(Publisher::class)->badges(Topics::user($request->user()));
        }
        $base = fn () => $request->user()->noticesHere();
        $scope = fn ($q, string $what) => match ($what) {
            'ours' => $q->where('data->important', true),
            'unread' => $q->whereNull('read_at'),
            default => $q,
        };

        return view('cabinet.notifications', [
            'items' => tap($scope($base(), $show)->latest()->paginate(40)->withQueryString(), fn ($p) => NoticeFaces::prime($p->items())),
            'unread' => $request->user()->unreadCount(),
            'show' => $show,
            'counts' => ['ours' => $scope($base(), 'ours')->whereNull('read_at')->count(), 'unread' => $scope($base(), 'unread')->count()],
        ]);
    }

    /** Пять последних — для шторки колокольчика. */
    public function latest(Request $request)
    {
        return view('cabinet.notifications-latest', [
            'items' => tap($request->user()->noticesHere()->latest()->limit(10)->get(), fn ($items) => NoticeFaces::prime($items)),
            'frame' => $request->header('Turbo-Frame', 'notifications-latest'),
        ]);
    }

    public function open(Request $request, string $id)
    {
        $item = $request->user()->notifications()->findOrFail($id);
        Impersonation::active() || $item->markAsRead();
        Delivery::opened($request->user(), $id, 'feed');
        // В XCAR Tasks — лента со шторкой этого уведомления.
        if (TasksView::here()) {
            return redirect('/account/notifications?notice='.$item->id);
        }

        return redirect(NoticeLink::for($item->data));
    }

    /**
     * Тап по строке ленты или карточке (`via=banner`) ведёт сразу на объект; прочитанность и открытие (`Delivery::opened`)
     * отмечаются маячком с клиента, значки — во всех вкладках.
     */
    public function seen(Request $request, string $id, Publisher $publish)
    {
        Delivery::opened($request->user(), $id, $request->input('via') === 'banner' ? 'banner' : 'feed');
        $item = Impersonation::active() ? null : $request->user()->unreadNotifications()->whereKey($id)->first();
        if ($item) {
            $item->markAsRead();
            $publish->badges(Topics::user($request->user()));
        }

        return response()->noContent();
    }

    /** Смахнули строку: прочитано ↔ не прочитано, ответ — та же строка стримом. Осознанное действие — и под «Войти как». */
    public function toggleRead(Request $request, string $id, Publisher $publish)
    {
        $item = $request->user()->notifications()->findOrFail($id);
        $item->read_at ? $item->markAsUnread() : $item->markAsRead();
        $publish->badges(Topics::user($request->user()));

        return response()
            ->view('cabinet.notification-row-stream', ['item' => $item->fresh()])
            ->header('Content-Type', 'text/vnd.turbo-stream.html');
    }

    public function readAll(Request $request, Publisher $publish)
    {
        // Колокольчик сам шлёт «прочитано» при открытии (ajax): за человека это не отмечается.
        // Кнопка «Всё прочитано» — осознанное действие, её слушаемся, как свайпа по строке.
        if (! ($request->ajax() && Impersonation::active()) && $request->user()->noticesHere()->whereNull('read_at')->update(['read_at' => now()])) {
            $publish->badges(Topics::user($request->user()));
        }

        return $request->ajax() ? response()->noContent() : back();
    }

    /** Экран настроек: каналы, о чём, тихие часы; строки сохраняются сами. */
    public function settingsPage(Request $request)
    {
        $user = $request->user();

        return view('cabinet.notification-settings', [
            'devices' => self::devices($user),
            'user' => $user,
            'categories' => Categories::for($user),
            'topics' => Categories::topics($user),
            'telegram' => Categories::telegram($user),
            'mail' => Categories::mail($user),
            'settings' => $user->notification_settings ?? [],
        ]);
    }

    public function settings(Request $request)
    {
        $user = $request->user();
        if (($topics = Categories::topics($user)) !== null && $request->boolean('topics_shown')) {
            return $this->saveTopics($request, $user, $topics);
        }
        $allowed = array_keys(Categories::for($user)['on']);
        $inTelegram = array_keys(Categories::telegram($user));
        // Прочие ключи (пуш, «напомнить позже» про Telegram) форма не присылает — их не теряем.
        $mailOn = array_values(array_intersect(array_keys(Categories::mail($user)), array_map('strval', (array) $request->input('mail_on', []))));
        $user->update(['notification_settings' => [
            'sound' => $request->boolean('sound'),
            'quiet' => $request->boolean('quiet'),
            // Форма присылает включённые категории — выключенные считаем от разрешённых.
            'off' => array_values(array_diff($allowed, array_map('strval', (array) $request->input('on', [])))),
        ] + ($user->telegram_chat_id ? ['telegram' => $request->boolean('telegram')] : [])
            // Что не слать в Telegram: из того, что туда вообще идёт, — не отмеченное (лента и пуш — по `off`). Строк не было
            // на экране (Telegram выключен) — прежний выбор не трогаем.
            + ($request->boolean('tg_shown') ? ['telegram_off' => array_values(array_diff($inTelegram, array_map('strval', (array) $request->input('tg', []))))] : [])
            // На почту — отмеченное из `Categories::mail`; включил хоть что-то — отписка из письма снимается. Почта не
            // подтверждена — тумблеры выключены и не приходят: прежний выбор не трогаем.
            + ($request->boolean('mail_shown') && $user->mailVerified() ? ['mail_on' => $mailOn] + ($mailOn ? ['mail' => true] : []) : [])
            + ($user->notification_settings ?? [])]);

        return back()->with('toast', 'Сохранено');
    }

    /**
     * «Тема × канал» менеджера и покупателя (19.11.2026): форма присылает включённые темы пуша (`push[]`) и Telegram (`tg[]`),
     * выключенные — от списка тем. У критичной обоих выключенными не бывает: вернём пуш. Прежний `off` (выключал всё) снимается.
     *
     * @param  array<string, array{label: string, critical: bool}>  $topics
     */
    private function saveTopics(Request $request, User $user, array $topics)
    {
        $keys = array_keys($topics);
        $tgShown = $request->boolean('tg_shown');
        $s = $user->notification_settings ?? [];
        $push = array_values(array_diff($keys, array_map('strval', (array) $request->input('push', []))));
        $tg = $tgShown ? array_values(array_diff($keys, array_map('strval', (array) $request->input('tg', [])))) : array_values(array_intersect($keys, $s['telegram_off'] ?? []));
        $tgWorks = $user->telegram_chat_id && $user->wantsTelegram();
        foreach ($topics as $key => $topic) {
            if ($topic['critical'] && in_array($key, $push, true) && (! $tgWorks || in_array($key, $tg, true))) {
                $push = array_values(array_diff($push, [$key]));
            }
        }
        $mailOn = array_values(array_intersect(array_keys(Categories::mail($user)), array_map('strval', (array) $request->input('mail_on', []))));
        $user->update(['notification_settings' => [
            'sound' => $request->boolean('sound'),
            'quiet' => $request->boolean('quiet'),
            'off' => [],
            'push_off' => $push,
            'telegram_off' => $tg,
        ] + ($user->telegram_chat_id ? ['telegram' => $request->boolean('telegram')] : [])
            + ($request->boolean('mail_shown') && $user->mailVerified() ? ['mail_on' => $mailOn] + ($mailOn ? ['mail' => true] : []) : [])
            + $s]);

        return back()->with('toast', 'Сохранено');
    }

    /** «Подтвердить» у почты в настройках: письмо со ссылкой (`SecurityLetter::verify`). */
    public function sendVerify(Request $request)
    {
        $user = $request->user();

        return back()->with('toast', SecurityLetter::verify($user) ? 'Письмо отправлено на '.$user->email : ($user->mailVerified() ? 'Почта уже подтверждена' : 'Письмо уже отправлено, нужно проверить почту'));
    }

    /** Ссылка из письма: тот же адрес, что был, — почта подтверждена; адрес сменили после письма — нет. */
    public function verifyMail(Request $request, User $user, string $hash)
    {
        $ok = $user->email && hash_equals(sha1((string) $user->email), $hash);
        if ($ok && ! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->saveQuietly();
        }

        return view('cabinet.mail-verified', ['user' => $user, 'ok' => $ok]);
    }

    public function test(Request $request)
    {
        $user = $request->user();
        $user->notify(new TestNotice);
        // Пуш — на каждое устройство, мимо фильтра приложения: подписку логистики и парковки «Проверить» раньше не задевало.
        $ok = Subscription::where('user_id', $user->id)->get()->filter(fn (Subscription $sub) => WebPushChannel::test($sub));
        // Итог по каналам (18.11.2026: «точно ли придёт») — куда ушло и чего нет.
        $crm = $ok->filter(fn (Subscription $s) => $s->host && Surface::fromHost($s->host) === Surface::Crm)->count();
        // Telegram — сразу и по факту (19.11.2026: тост писал «Telegram» по одной настройке, даже когда бот был заблокирован).
        $tg = $user->wantsTelegram() ? app(TelegramChannel::class)->send($user, new TestNotice) : null;
        $went = array_filter(['лента', $tg?->status === 'sent' ? 'Telegram' : null,
            $ok->isNotEmpty() ? 'пуш на '.$ok->count().' '.Plural::of($ok->count(), ['устройство', 'устройства', 'устройств']) : null]);
        $toast = 'Отправили: '.implode(', ', $went);
        if ($tg && $tg->status !== 'sent') {
            return back()->with('toast-danger', $toast.'. Сообщение в Telegram не отправилось');
        }
        if ($user->isStaff() && ! $crm) {
            return back()->with('toast-danger', $toast.'. В CRM пуши не включены ни на одном устройстве');
        }

        return back()->with('toast', $toast);
    }

    /**
     * Где у человека включены пуши — строкой под «На это устройство» (18.11.2026: начальник включил их только на xcar.ru на Маке,
     * а уведомления сделок живут в CRM — ни одного пуша за неделю). @return list<string>
     */
    public static function devices(User $user): array
    {
        return Subscription::where('user_id', $user->id)->whereNull('failed_at')->get()->map(function (Subscription $s) {
            $app = match ($s->host ? Surface::fromHost($s->host) : Surface::Site) {
                Surface::Crm => 'CRM', Surface::Park => 'парковка', Surface::Logistics => 'логистика',
                Surface::Partner => 'XCAR B2B', Surface::Chat => 'XCAR Chat', Surface::Mail => 'XCAR Mail', Surface::Pay => 'XCAR Pay', Surface::Tasks => 'XCAR Tasks', default => 'xcar.ru',
            };
            $agent = (string) $s->agent;
            $device = match (true) {
                str_contains($agent, 'iPhone') => 'iPhone', str_contains($agent, 'iPad') => 'iPad', str_contains($agent, 'Android') => 'Android',
                str_contains($agent, 'Macintosh') => 'Mac', str_contains($agent, 'Windows') => 'Windows', default => 'компьютер',
            };

            return $app.' на '.$device;
        })->unique()->values()->all();
    }

    /**
     * Из письма, без входа: подписанная ссылка выключает почту; «Вернуть» — включает. Почтовик отписывает одним нажатием
     * POST-ом с `List-Unsubscribe=One-Click` (RFC 8058) — это отписка, а не «Вернуть»; токена у него нет (исключение CSRF).
     */
    public function unsubscribe(Request $request, User $user)
    {
        if ($request->isMethod('post') && $request->input('List-Unsubscribe') === 'One-Click') {
            $user->update(['notification_settings' => ['mail' => false] + ($user->notification_settings ?? [])]);

            return response()->noContent();
        }
        if ($request->isMethod('post')) {
            $user->update(['notification_settings' => ['mail' => true] + ($user->notification_settings ?? [])]);

            return back()->with('toast', 'Письма снова приходят');
        }
        if ($user->wantsMail()) {
            $user->update(['notification_settings' => ['mail' => false] + ($user->notification_settings ?? [])]);
        }

        return view('cabinet.unsubscribed', ['user' => $user]);
    }
}

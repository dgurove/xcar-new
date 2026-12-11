<?php

namespace App\Live;

use App\Chats\Chat;
use App\Notifications\Notice;
use App\Notifications\NoticeLink;
use App\Notifications\TasksView;
use App\Support\Surface;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

/**
 * Карточка уведомления для живого канала: готовая разметка `x-ui.banner` и то, что нужно клиенту, чтобы решить, где и
 * как её показать (banner_controller). surface — приложение, где она живёт: `park` — только на парковке, `crm` — только
 * в CRM, пусто — везде, кроме парковки. sound — звенит, но уходит сама (важная звенит всегда и висит до нажатия).
 *
 * @phpstan-type Payload array{id: string, subject: ?string, important: bool, sound: bool, surface: ?string, notice: bool, hrefs: array<string, string>, html: string, sheets?: array<string, string>}
 */
final class Banner
{
    /** @return Payload */
    public static function of(Notice $notice, string $id, ?User $reader = null, bool $sound = false): array
    {
        // Сотрудник XCAR на карточке менеджера и покупателя — без лица (13.11.2026, владелец: администрация везде обезличена),
        // логотипа вендора у них тоже нет (19.11.2026, владелец: «вендоров менеджерам не показываем нигде»).
        $actor = $notice->actor();
        $actor = $actor?->isStaff() && ! $reader?->isStaff() ? null : $actor;

        $car = $notice->car();

        $banner = self::make($id, $notice->titleFor($reader), $notice->textFor($reader), $notice->href(), $actor, $notice->icon(),
            $notice->important(), $notice->subject(), $notice->surface(), $sound, $notice->alarm(), notice: true,
            car: $car, brief: $car ? $notice->briefFor($reader) : null, vendor: $actor || ! $reader?->isStaff() ? null : $notice->vendor());
        // Сделка карточки — шторкой там, где она есть (29.11.2026): в XCAR Tasks и над лентой CRM и сайта (`TasksView::sheet`;
        // клиент берёт адрес своего приложения, если шторка на странице).
        if ($reader && $notice->href()) {
            $data = ['href' => $notice->href(), 'subject' => $notice->subject()];
            $banner['sheets'] = array_filter(array_combine(
                ['tasks', 'crm', 'site'],
                array_map(fn (Surface $s) => TasksView::sheet($data, $reader, $s), [Surface::Tasks, Surface::Crm, Surface::Site]),
            ));
        }

        return $banner;
    }

    /** Событие без уведомления в ленте (письмо в ящик, файлы из письма): тихо, уходит само. @return Payload */
    public static function plain(string $title, ?string $href, string $icon, ?Surface $surface): array
    {
        return self::make((string) Str::uuid(), $title, null, $href, null, $icon, false, null, $surface);
    }

    /**
     * Сообщение чата — важное, тема — чат: следующее сообщение того же чата заменяет карточку. Сотрудникам о чате
     * площадки — только в CRM (`surface`). @return Payload
     */
    public static function chat(string $from, string $text, string $href, ?User $author, int $chat, ?Surface $surface = null): array
    {
        return self::make((string) Str::uuid(), $from, $text, $href, $author, 'chat', true, Chat::subject($chat), $surface);
    }

    /** @return Payload */
    private static function make(string $id, string $title, ?string $text, ?string $href, ?User $user, string $icon, bool $important, ?string $subject, ?Surface $surface, bool $sound = false, bool $alarm = false, bool $notice = false,
        ?string $car = null, ?string $brief = null, ?Vendor $vendor = null): array
    {
        $html = Blade::render('<x-ui.banner :id="$id" :title="$title" :text="$text" :href="$href" :user="$user" :icon="$icon" :important="$important" :subject="$subject" :alarm="$alarm" :notice="$notice" :car="$car" :brief="$brief" :vendor="$vendor"/>',
            compact('id', 'title', 'text', 'href', 'user', 'icon', 'important', 'subject', 'alarm', 'notice', 'car', 'brief', 'vendor'));

        // Адрес под каждое приложение: клиент ставит свой (путь сайта в CRM — «Такой страницы нет»).
        $hrefs = $href === null ? [] : array_combine(
            array_map(fn (Surface $s) => $s->value, Surface::cases()),
            array_map(fn (Surface $s) => NoticeLink::for(['href' => $href, 'subject' => $subject], $s), Surface::cases()),
        );

        return ['id' => $id, 'subject' => $subject, 'important' => $important, 'sound' => $sound, 'surface' => $surface?->value, 'notice' => $notice, 'hrefs' => $hrefs, 'html' => trim($html)];
    }
}

<?php

namespace App\Notifications\Jobs;

use App\Notifications\Notice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Кому и куда слать уведомление — в очереди, а не в запросе (12.12.2026, владелец: «чтобы кнопки шустрые»). Laravel ставит
 * уведомление в очередь по заданию на канал и для этого зовёт `Notice::via` каждого получателя прямо в запросе — а наш `via`
 * считает ответственных и вкладки сделки (`Responsibility::wants`, `tabsOf`, `personalTo`): на кнопке шага CRM это было 86 из
 * 183 запросов, на «Принять» — 139 из 338. Теперь запрос ставит одно это задание (`NoticeChannels::send`), а воркер зовёт тот
 * же `send` — дальше всё как было: `via`, задание на канал, повторы, журнал «Доставка». В консоли и очереди — сразу, как было.
 */
final class DeliverNotice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Тест включает веб-путь в консоли. */
    public static bool $force = false;

    public int $tries = 3;

    /**
     * @param  class-string<Model>  $model
     * @param  list<int|string>  $ids
     */
    public function __construct(public string $model, public array $ids, public Notice $notice)
    {
        $this->onQueue('notifications');
    }

    /** Откладывать ли: веб-запрос (или тест) и все получатели — модели одного вида (не `Notification::route`). */
    public static function defers(mixed $notifiables): ?string
    {
        if (app()->runningInConsole() && ! self::$force) {
            return null;
        }
        $list = $notifiables instanceof \Illuminate\Support\Collection ? $notifiables->all() : (is_array($notifiables) ? $notifiables : [$notifiables]);
        if ($list === []) {
            return null;
        }
        $class = get_class(reset($list));
        foreach ($list as $n) {
            if (! $n instanceof Model || get_class($n) !== $class || ! $n->exists) {
                return null;
            }
        }

        return $class;
    }

    public function handle(ChannelManager $channels): void
    {
        $byId = $this->model::query()->whereKey($this->ids)->get()->keyBy(fn (Model $m) => $m->getKey());
        $users = collect($this->ids)->map(fn ($id) => $byId->get($id))->filter()->values();
        if ($users->isNotEmpty()) {
            $channels instanceof \App\Notifications\NoticeChannels ? $channels->deliver($users, $this->notice) : $channels->send($users, $this->notice);
        }
    }
}

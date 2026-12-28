<?php

namespace App\Tasks;

use App\Offers\CarWindow;
use App\Offers\Offer;
use App\Support\Surface;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Once;
use Throwable;

/**
 * Сторож «задача = шаг» (22.12.2026, `tasks:audit`): окно машины каждой открытой задачи глазами её исполнителя — в текущем шаге
 * «Хода сделки» стоит дело задачи (`data-now`, `Workflow\Now`) и кнопка или строка, что его делает; лаймовая кнопка в шаге одна.
 * Дорожка вывоза, гараж, «Неразобранное» — у себя. Ничего не пишет.
 */
final class Audit
{
    /** Где дело не в ходе сделки: вид → что должно быть в окне (XPath). */
    private const ELSEWHERE = [
        // Исполнитель вывоза и СДЭК: из своей стопки дорожка «Вывоз» первая.
        'pickup_assign' => '//*[contains(@class,"order-first")]//button[starts-with(@data-emit-event-param,"pickup-") and contains(@class,"btn")]',
        'cdek' => '//*[contains(@class,"order-first")]//form[contains(@action,"/docs")]',
        'unsorted' => '//form[contains(@action,"/sorted")]',
        // Новая цена сделки — кнопками под своей строкой «Продажи» (28.12.2026).
        'price_talk' => '//button[contains(@data-emit-event-param,"price-sale-") and contains(@class,"btn")]',
        'garage_after' => '//*[contains(@class,"box")]//button[contains(@class,"btn")]',
    ];

    /** @return Collection<int, array{kind: string, key: string, number: string, ok: bool, why: string}> */
    public function __invoke(?string $kind = null): Collection
    {
        $tasks = Task::open()->staff()->awake()->where('origin', Task::SYSTEM)->whereNotNull('offer_id')->when($kind, fn ($q) => $q->where('kind', $kind))
            ->with(['users', 'offer'])->orderBy('kind')->orderBy('id')->get();

        return $tasks->map(function (Task $task) {
            try {
                [$ok, $why] = $this->check($task);
            } catch (Throwable $e) {
                [$ok, $why] = [false, 'окно не рисуется: '.mb_substr($e->getMessage(), 0, 160)];
            }

            return ['kind' => $task->kind->value, 'key' => $task->key, 'number' => (string) $task->offer?->number, 'ok' => $ok, 'why' => $why];
        });
    }

    /** @return array{0: bool, 1: string} */
    private function check(Task $task): array
    {
        $user = $task->users->first();
        if (! $user || ! $task->offer) {
            return [false, 'нет исполнителя или машины'];
        }
        $request = Request::create(Surface::Crm->url('/?open='.$task->kind->value.'&peek='.$task->offer->number), 'GET');
        // Страница читает сессию (`session('open-pay')`), а в консоли её нет — пустая, в памяти.
        $request->setLaravelSession(new \Illuminate\Session\Store('audit', new \Illuminate\Session\ArraySessionHandler(5)));
        app()->instance('request', $request);
        app()->instance(Surface::class, Surface::Crm);
        auth()->setUser($user);
        $request->setUserResolver(fn () => $user);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
        Once::flush();
        $html = CarWindow::of($request, Offer::findOrFail($task->offer_id))?->render();
        if (! $html) {
            return [false, 'окно этой машины исполнителю закрыто'];
        }
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
        $x = new DOMXPath($dom);
        if ($path = self::ELSEWHERE[$task->kind->value] ?? null) {
            return $x->query($path)->length ? [true, 'у себя'] : [false, 'действия в окне нет'];
        }
        $todo = \App\Workflow\Now::todoOf($task);
        $step = $x->query('//*[@data-now="'.$todo.'"]')->item(0);
        // Сделки ещё нет — письмо о вывозе у модератора плашкой, без хода сделки (27.12.2026).
        if (! $step && $task->kind === Kind::PickupMail && $x->query('//form[contains(@action,"/pickup-letter-done")]')->length) {
            return [true, 'у себя'];
        }
        if (! $step) {
            $other = $x->query('//*[@data-now]')->item(0);

            return [false, $other instanceof DOMElement ? 'в шаге другое дело: '.$other->getAttribute('data-now') : 'в ходе сделки дела нет'];
        }
        // Кнопки шага — видимые: не в шторках и не в «⋯».
        $shown = './/*[(self::button or self::a) and not(ancestor::dialog) and not(ancestor::*[@hidden]) and %s]';
        $acts = $x->query(sprintf($shown, '(contains(concat(" ",@class," ")," btn ") or contains(@class,"step-task"))'), $step)->length;
        // «Отправить» у строки ссылки (`x-ui.share-link`) и «Скачать» у документа (лаймовая — решение владельца 27.12.2026) — кнопки строки, а не шага.
        $lime = $x->query(sprintf($shown, 'contains(@class,"btn-accent") and not(contains(@data-action,"copy#share")) and normalize-space(.)!="Скачать"'), $step)->length;
        $title = trim((string) $x->query('.//*[contains(@class,"step-title")]', $step)->item(0)?->textContent);

        $red = $x->query(sprintf($shown, 'contains(@class,"btn-danger") or contains(@class,"step-task")'), $step)->length;

        return match (true) {
            $acts === 0 => [false, '«'.$title.'»: кнопки нет'],
            $lime > 1 => [false, '«'.$title.'»: лаймовых кнопок '.$lime],
            // Громкое дело — с главной кнопкой: одни серые не говорят, что нажать (22.12.2026, «Выставить счёт» с одной «Оплатил…»).
            ! $task->quiet && $lime === 0 && $red === 0 => [false, '«'.$title.'»: главной кнопки нет'],
            default => [true, $title],
        };
    }
}

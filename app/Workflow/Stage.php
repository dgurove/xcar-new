<?php

namespace App\Workflow;

use App\Billing\WorkDays;
use App\Http\Admin\MailController;
use App\Mail\Template;
use App\Offers\CarPlace;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\SupplierLetterWait;
use App\Support\FastAttributes;
use App\Support\OneCar;
use App\Support\ShowMemo;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Этап — наша кухня: чей ход, сколько ждём, что становится с машиной и
 * какими кнопками отсюда уходят. Менеджер видит блок, а с этапа наружу
 * выходит только просьба к нему — там, где его ход.
 */
#[Fillable([
    'workflow_id', 'block_id', 'name', 'position', 'waits_for', 'limit_minutes', 'limit_workdays', 'deadline_source',
    'offer_state', 'car_place', 'ask_title', 'ask_text', 'asks', 'fields', 'staff_fields', 'template_id', 'performer_ids',
])]
class Stage extends Model
{
    use FastAttributes;

    /**
     * Шаг «Новые реквизиты» (13.12.2026, `Offers\Actions\BuyerChangedForSupplier`): покупатель сменился после счёта поставщика —
     * письмо «перевыставить счёт», ждём новый счёт. Шаг реквизитов (`isRequisitesStep`), но не первый: письмо с реквизитами
     * маршрута (`Deal::requisitesLetterUrl`) — не он.
     */
    public const REISSUE = 'Новые реквизиты';

    /**
     * Шаг «Новая цена продажи» (20.12.2026, `Offers\Actions\AskNewPrice`): менеджер отказался по новой закупочной или цена продажи стала
     * ниже закупочной — машина снята с витрины, решает админ кнопками плашки (`SetNewPrice`, `RefuseDeal::drop`), а не выходами шага.
     */
    public const NEW_PRICE = 'Новая цена продажи';

    protected $table = 'workflow_stages';

    protected function casts(): array
    {
        return [
            'waits_for' => WaitsFor::class,
            'deadline_source' => DeadlineSource::class,
            'offer_state' => OfferState::class,
            'car_place' => CarPlace::class,
            'asks' => Asks::class,
            'fields' => 'array',
            'staff_fields' => 'array',
            // «Кто делает» этапа «Ждём нас» (13.12.2026, `App\Tasks\Owners`): задача шага без своего вида — им.
            'performer_ids' => 'array',
            'limit_minutes' => 'int',
            'limit_workdays' => 'bool',
        ];
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    public function block(): BelongsTo
    {
        return $this->belongsTo(Block::class, 'block_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class, 'template_id');
    }

    public function exits(): HasMany
    {
        return $this->hasMany(Outcome::class, 'stage_id')->orderBy('position');
    }

    /**
     * Этап до сделки: с него принимают подтверждение («Выбор подтверждения»). Идущую сделку на него не возвращают ни «Отменить шаг»,
     * ни «Вернуть на этот шаг» (26.11.2026, 779934/2026: Андрей откатил гараж Ананьева с «Оплаты поставщику» на выбор — сделка жива,
     * а вперёд с выбора пути нет: «Подтверждение принято» при сделке закрыто, строка ушла в «Не распределено»).
     */
    public function beforeDeal(): bool
    {
        return $this->loadedExits()->contains(fn (Outcome $e) => $e->acceptsBid());
    }

    /** Предложение с идущей сделкой нельзя вернуть на этап до неё (`beforeDeal`). */
    public static function dealLocked(Offer $offer, self $to): bool
    {
        return in_array($offer->state, [OfferState::Sold, OfferState::Garage], true) && $to->beforeDeal();
    }

    /**
     * Этап сделки: с черновика и приёма до него не дойти, не приняв подтверждение. Без живой сделки на него не откатывают
     * (21.12.2026, владелец: «Отменить «Отказываюсь»» вело на шаг отменённой сделки, `StepBack::undoable`). `offer_state` тут не
     * помощник — у большинства шагов сделки он пуст.
     */
    public function needsDeal(): bool
    {
        return ! in_array($this->id, self::withoutDeal($this->workflow_id), true);
    }

    /**
     * Этапы маршрута, куда попадают без сделки: от черновика и приёма по выходам, кроме «Подтверждение принято», до первого этапа
     * со сделкой («Продано», «Гараж», конец, отказ поставщика); «Новая цена продажи» — без входящего выхода (`AskNewPrice`), тоже здесь.
     *
     * @return list<int>
     */
    public static function withoutDeal(int $workflowId): array
    {
        return once(function () use ($workflowId) {
            $stages = self::where('workflow_id', $workflowId)->get()->keyBy('id');
            $dealt = [OfferState::Sold, OfferState::Garage, OfferState::Delivered, OfferState::Cancelled];
            $queue = $stages->filter(fn (self $s) => in_array($s->offer_state, [OfferState::Draft, OfferState::Open], true) || $s->name === self::NEW_PRICE)->keys()->all();
            $seen = [];
            while ($queue) {
                $id = array_shift($queue);
                if (isset($seen[$id]) || ! ($stage = $stages->get($id))) {
                    continue;
                }
                $seen[$id] = true;
                foreach ($stage->loadedExits() as $exit) {
                    $to = $stages->get($exit->to_stage_id);
                    if ($to && ! $exit->acceptsBid() && ! in_array($to->offer_state, $dealt, true)) {
                        $queue[] = $to->id;
                    }
                }
            }

            return array_keys($seen);
        });
    }

    /**
     * Исходы для того, кто жмёт, и той ветки, что сейчас идёт: на продаже — сделка (гаражная «платим мы» видит
     * гаражную ветку вместо покупательской), на вывозе — куда везём (`Outcome::fits`). Без сделки — как у обычной.
     *
     * @return Collection<int, Outcome>
     */
    public function exitsFor(Actor $actor, ?Deal $deal = null): Collection
    {
        $exits = $this->loadedExits()->where('actor', $actor)->filter(fn (Outcome $e) => $e->fits($deal))->values();
        // Сделка через поставщика (`Deal::viaSupplier`, 30.11.2026): менеджера нет, его ответы («Автомобиль забрал», «Оплатил»,
        // «Договор приложен») — кнопки сотрудника по письму поставщика; куда сотрудник и так может (свой выход туда же) — не дублируем.
        if ($actor === Actor::Staff && self::staffForManager($deal)) {
            $to = $exits->pluck('to_id')->all();
            $exits = $exits->concat($this->loadedExits()->where('actor', Actor::Manager)->filter(fn (Outcome $e) => $e->fits($deal) && ! in_array($e->to_id, $to, true)))->values();
        }

        return $exits;
    }

    /** Ответы менеджера жмёт сотрудник: менеджера у сделки нет (через поставщика, «Себе», гараж «Себе» — `Deal::noManager`). */
    public static function staffForManager(?Deal $deal): bool
    {
        return (bool) $deal?->noManager();
    }

    /**
     * Шаг договора с покупателем (14.11.2026, «Уже продана…» / «Договор уже подписан»): «Подписанный договор» (ПСБ, Т-Банк,
     * Совкомбанк), «Подготовка договора», «Время подписания», «Запись на подписание», «Подписание» (Альфа), «Подписание
     * документов» (общий маршрут) — по названию и заголовку просьбы; здесь «Уже продана» с неподписанным договором встаёт.
     */
    public function aboutContract(): bool
    {
        return (bool) preg_match('/договор|подписан/iu', $this->name.' '.$this->ask_title);
    }

    /**
     * Этап оплаты: менеджер выходит из него «Оплатил, документ приложен» (до 10.11.2026 — «Платёжное поручение приложено»). Ход на нём зависит от счёта — без счёта
     * ждём нас (`Position::awaitsInvoice`). Одна дверь вместо сравнения подписи по месту.
     */
    public function isPayStep(): bool
    {
        // По всем веткам: у гаражной «платим мы» тот же этап, а без сделки её выходы `exitsFor` не отдаёт.
        return $this->loadedExits()->contains(fn (Outcome $e) => $e->actor === Actor::Manager && $e->isPayExit());
    }

    /**
     * Проверка оплаты (Совкомбанк, общий маршрут): менеджер уже нажал «Оплатил», наш исход «Оплата получена» (30.11.2026). Деньги
     * без счёта (`MoneyIn`) закрывают и его: иначе сделка, где «Оплатил» прошёл, а деньги пришли выпиской, ждала руки.
     */
    public function isPayCheck(): bool
    {
        return ! $this->isPayStep() && $this->loadedExits()->contains(fn (Outcome $e) => $e->actor === Actor::Staff
            && str_starts_with(mb_strtolower($e->label), 'оплата получена'));
    }

    /** Проверяем мы и нам («Проверка оплаты»), а не ждём подтверждения поставщика («Подтверждение оплаты» Альфы), 22.12.2026. */
    public function isOurPayCheck(): bool
    {
        return $this->waits_for === WaitsFor::Us && $this->isPayCheck();
    }

    /**
     * Этап нашей оплаты поставщику (19.10.2026, владелец: «постоянно всплывает ввод № и даты платёжки»): «Оплата поставщику»,
     * «… в гараж», «Перевод поставщику с Р.О.С.» — поля платёжки (`payFields`). Их вписывают выходом отсюда, когда заплатили,
     * а не входом сюда (`Outcome::staffFields`): на «Договор получен» оплаты ещё нет.
     */
    public function paysOut(): bool
    {
        return $this->payFields() !== [];
    }

    /** @return list<array{key: string, label: string, type: string}> */
    public function payFields(): array
    {
        return array_values(array_filter($this->staff_fields ?? [], fn (array $f) => self::isPayField($f)));
    }

    public static function isPayField(array $field): bool
    {
        return preg_match('/оплат|платёж|платеж|перевод/u', mb_strtolower((string) ($field['label'] ?? ''))) === 1;
    }

    /**
     * Этап с письмом поставщику (11.10.2026): шаблон письма и ход поставщика — «Согласование с поставщиком» Альфы
     * («Письмо о покупке»), «Подтверждение покупки». Пока письмо не ушло — ход наш, срок ответа
     * считается от письма (`Position::letterStatus`, `Offers\Listeners\MarkSupplierLetter`).
     */
    public function isLetterStep(): bool
    {
        return $this->template_id !== null && $this->waits_for === WaitsFor::Supplier;
    }

    /**
     * Документы поставщику по продаже (Совкомбанк, 23.11.2026): шаблон шага прикладывает договор (`Template::SALE_DOCS`). Письмо
     * ушло или «без письма» — шаг проходит сам: ответа Совкомбанк не шлёт.
     */
    public function isSupplierDocs(): bool
    {
        return $this->isLetterStep() && $this->template?->attach === Template::SALE_DOCS;
    }

    /** «Новые реквизиты»: покупатель сменился после счёта поставщика (`REISSUE`). */
    public function isReissueStep(): bool
    {
        return $this->name === self::REISSUE;
    }

    /** Шаг письма с реквизитами для счёта (`{{ buyer }}` в шаблоне, 03.11.2026, Альфа). */
    public function isRequisitesStep(): bool
    {
        return $this->isLetterStep() && preg_match('/\{\{ ?buyer ?\}\}/', (string) $this->template?->body) === 1;
    }

    /** Ждём согласия менеджера взять сделку в работу («Беру в работу»). */
    public function asksConsent(): bool
    {
        return $this->loadedExits()->contains(fn (Outcome $e) => $e->takes());
    }

    /** Этап получения автомобиля: менеджер жмёт «Автомобиль забрал» (Совкомбанк — счетов до него нет). */
    public function isPickupStep(): bool
    {
        return $this->loadedExits()->contains(fn (Outcome $e) => $e->actor === Actor::Manager && mb_strtolower($e->label) === 'автомобиль забрал');
    }

    /**
     * Шаг связи перед получением (Т-Страхование «Связаться с владельцем» → «Забрать автомобиль»): исход менеджера ведёт на шаг
     * получения. Вывоз знает и его (18.11.2026, владелец: «почему менеджер должен связываться с владельцем и забирать, если в
     * логистике уже отмечено, что она вывезена»): везёт логистика — ход наш, привезли — шаг проходит сам (`SyncHandover`).
     */
    public function contactExit(): ?Outcome
    {
        return $this->isPickupStep() ? null
            : $this->loadedExits()->first(fn (Outcome $e) => $e->actor === Actor::Manager && $e->to?->isPickupStep());
    }

    /** Шаг получения или связи перед ним — шаги, которые ведёт вывоз. */
    public function handsStep(): bool
    {
        return $this->isPickupStep() || $this->contactExit() !== null;
    }

    /** «Собираем заявку поставщику» (Каркаде): исход «Заявка отправлена» жмёт само письмо заявки по всем сделкам вендора. */
    public function isRequestStep(): bool
    {
        return $this->loadedExits()->contains(fn (Outcome $e) => mb_strtolower($e->label) === 'заявка отправлена');
    }

    /**
     * Сделка ещё согласуется: поставщик может отказать («Поставщик согласовал» / «Поставщик отказал» — у Каркаде и на
     * «Собираем заявку поставщику», пока заявка не ушла) или ждём согласия менеджера «Беру в работу». Счетов на таком этапе
     * нет — их ставит первый вход дальше (`AgreeDeal`, 09.10.2026).
     * «Подтверждение покупки» Альфы и Энергогаранта (мы написали «подтверждаем актуальность», ждём «просим реквизиты» или счёт) —
     * тоже согласование (11.12.2026, владелец: «только после того, как Альфа попросила прислать реквизиты, имеет смысл ссылку на
     * оплату выставлять; на „подтверждаем актуальность“ они могут и полгода не отвечать»): до того сделка была «согласована» сразу
     * после «Беру в работу».
     */
    public function isAgreement(): bool
    {
        // «Ждём письмо поставщика» (Т-Страхование, `SupplierLetterWait`, 15.11.2026) — тоже согласование: счёта ещё нет.
        return $this->loadedExits()->contains(fn (Outcome $e) => preg_match('/^поставщик (согласовал(?! осмотр)|отказал|просит реквизиты|сразу выставил|сразу прислал)/u', mb_strtolower($e->label)) === 1
            || $e->takes() || $e->label === SupplierLetterWait::EXIT);
    }

    /** Выход менеджера «Оплатил, документ приложен» этого этапа — его жмут заявка об оплате и сама оплата. */
    public function payExit(?Deal $deal = null): ?Outcome
    {
        return $this->exitsFor(Actor::Manager, $deal)->first(fn (Outcome $e) => $e->isPayExit());
    }

    public function awaitsManager(?Deal $deal = null): bool
    {
        return $this->exitsFor(Actor::Manager, $deal)->isNotEmpty();
    }

    /** Наш исход, ведущий на этап с таким состоянием оффера: так кнопка «Выставить в продажу» догоняет маршрут. */
    public function exitInto(OfferState $state, ?Deal $deal = null): ?Outcome
    {
        return $this->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $e) => $e->to?->offer_state === $state);
    }

    public function timerExit(): ?Outcome
    {
        return $this->exitsFor(Actor::Timer)->first();
    }

    /** countdown — ждём менеджера или поставщика и срок есть; stopwatch — кого-то ждём без срока; none. */
    public function timerMode(): string
    {
        return match (true) {
            $this->waits_for === WaitsFor::Nobody => 'none',
            $this->paysOut() => 'stopwatch',
            $this->deadline_source !== DeadlineSource::Own || $this->limit_minutes !== null => 'countdown',
            default => 'stopwatch',
        };
    }

    /**
     * Срок отправить письмо поставщику, пока оно не ушло (18.10.2026, владелец: наш ход без срока «не виден нигде» —
     * письма висели по 5 дней): до 21:00 того же дня по Москве, вошли после 18:00 — до 12:00 следующего. Ушло — срок
     * ответа поставщика от письма (`MarkSupplierLetter`).
     */
    public static function letterDeadline(Carbon $enteredAt): Carbon
    {
        $at = $enteredAt->copy()->setTimezone('Europe/Moscow');

        return ($at->hour < 18 ? $at->setTime(21, 0) : $at->addDay()->setTime(12, 0))->setTimezone(config('app.timezone'));
    }

    /**
     * Нашей оплате поставщику срока нет (04.12.2026, владелец: «не надо писать, что у нас на это три дня, из-за этого куча
     * просрочек; не таймер, а секундомер — сколько прошло с оплаты»): в шаге — «с оплаты …» (`x-route.who`).
     */
    public function deadlineFrom(Carbon $enteredAt): ?Carbon
    {
        return $this->limit_minutes !== null && $this->waits_for !== WaitsFor::Nobody && ! $this->paysOut()
            ? self::addLimit($enteredAt, $this->limit_minutes, (bool) $this->limit_workdays)
            : null;
    }

    /**
     * Срок от момента: календарные минуты или рабочие дни (19.01.2027, начальник: «3 дня» с пятницы горели в понедельник утром) —
     * выходные не считаются, время суток то же (пт 15:00 + 1 раб. дн = пн 15:00). Рабочие дни — только целыми сутками.
     */
    public static function addLimit(Carbon $from, int $minutes, bool $workdays): Carbon
    {
        return $workdays ? WorkDays::add($from, intdiv($minutes, 1440)) : $from->copy()->addMinutes($minutes);
    }

    /** Обратно к `addLimit`: откуда тикали часы, если срок такой. */
    public static function subLimit(Carbon $deadline, int $minutes, bool $workdays): Carbon
    {
        return $workdays ? WorkDays::sub($deadline, intdiv($minutes, 1440)) : $deadline->copy()->subMinutes($minutes);
    }

    /**
     * Срок словом — одна функция на доску маршрута, экран «Таймеры», форму и шаг: «3 раб. дн», «1 д 12 ч», «90 мин» → «1 ч 30 мин»;
     * чужой источник — его имя («срок приёма подтверждений»), без срока — null.
     */
    public function limitLabel(): ?string
    {
        if ($this->deadline_source !== DeadlineSource::Own) {
            return mb_strtolower($this->deadline_source->label());
        }

        return self::durationLabel($this->limit_minutes, (bool) $this->limit_workdays);
    }

    public static function durationLabel(?int $minutes, bool $workdays = false): ?string
    {
        if ($minutes === null) {
            return null;
        }
        if ($workdays) {
            return intdiv($minutes, 1440).' раб. дн';
        }
        $d = intdiv($minutes, 1440);
        $h = intdiv($minutes % 1440, 60);
        $m = $minutes % 60;

        return implode(' ', array_filter([$d ? $d.'д' : null, $h ? $h.'ч' : null, $m ? $m.'мин' : null])) ?: '0мин';
    }

    /** Срок этапа для оффера, если войти в него сейчас: свой, конец приёма подтверждений, срок страховой или 17:00 завтра. */
    public function deadlineFor(Offer $offer, Carbon $now): ?Carbon
    {
        return match ($this->deadline_source) {
            DeadlineSource::BidsClose => $offer->bids_close_at,
            DeadlineSource::InsurerDeadline => $offer->insurer_deadline_at?->copy()->endOfDay(),
            DeadlineSource::NextDay17 => $now->copy()->setTimezone('Europe/Moscow')->addDay()->setTime(17, 0)->setTimezone(config('app.timezone')),
            DeadlineSource::Own => $this->deadlineFrom($now),
        };
    }

    /**
     * Подстановки шаблона писем в заголовке (11.11.2026, Альфа: «Подписание договора {{ signing }}» — время, что выбрал
     * менеджер): со сделкой — значения, без неё — пусто.
     */
    public function managerTitle(?Deal $deal = null): string
    {
        $title = $this->ask_title ?: ($this->block?->name ?? $this->name);
        if (! str_contains($title, '{{')) {
            return $title;
        }
        $values = $deal?->offer ? MailController::placeholders($deal->offer) : [];
        $title = (string) preg_replace_callback('/\{\{ ?(\w+) ?\}\}/u', fn ($m) => (string) ($values[$m[1]] ?? ''), $title);

        return trim((string) preg_replace('/\s{2,}/u', ' ', $title));
    }

    public function managerText(): ?string
    {
        return $this->ask_text ?: $this->block?->text;
    }

    /** Поля с ключами: ключ считается из подписи один раз и дальше не меняется, иначе осиротели бы записанные ответы. */
    public static function keyFields(array $fields): array
    {
        $result = [];
        $taken = [];
        foreach ($fields as $field) {
            $label = trim((string) ($field['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $key = trim((string) ($field['key'] ?? '')) ?: (Str::slug($label, '_') ?: 'pole');
            $unique = $key;
            for ($n = 2; in_array($unique, $taken, true); $n++) {
                $unique = "{$key}_{$n}";
            }
            $taken[] = $unique;
            $result[] = ['key' => $unique, 'label' => $label, 'type' => in_array($field['type'] ?? '', ['text', 'number', 'date', 'datetime', 'textarea'], true) ? $field['type'] : 'text'];
        }

        return $result;
    }

    public function loadedExits(): Collection
    {
        if ($this->relationLoaded('exits')) {
            return $this->exits;
        }
        // На показе — выходы всех этапов двумя запросами на запрос, а не по запросу на этап (18.11.2026: счётчики сайта
        // спрашивали «шаг ли это оплаты» у десятка этапов на каждой странице и на каждом `/live/badges` — 10 запросов из
        // 23). Маршрутов десятки строк. В действиях и очереди (`ShowMemo` там не помнит) — по-прежнему свой запрос.
        if (app()->runningInConsole() || ! request()->isMethodSafe()) {
            return $this->exits()->with('to')->get();
        }

        // Лестница этого маршрута уже прочитана — выходы оттуда.
        if ($read = Path::readStages($this->workflow_id)?->firstWhere('id', $this->id)) {
            return $read->exits;
        }
        // Одна машина живёт в одном маршруте из шестнадцати (29.12.2026): первый маршрут — своей выборкой, все сразу — только когда
        // спросили второй.
        $own = OneCar::is() && ShowMemo::get('stage-exits:first', fn () => $this->workflow_id) === $this->workflow_id;
        $exits = ShowMemo::get($own ? 'stage-exits:own' : 'stage-exits', fn () => Outcome::with('to')
            ->when($own, fn ($q) => $q->whereIn('stage_id', self::where('workflow_id', $this->workflow_id)->select('id')))
            ->orderBy('position')->get()->groupBy('stage_id'));

        return $exits->get($this->id) ?? new Collection;
    }
}

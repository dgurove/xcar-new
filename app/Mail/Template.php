<?php

namespace App\Mail;

use App\Support\FastAttributes;
use App\Workflow\Stage;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Заготовка письма: тема и тело с подстановками {{ number }}, {{ car }}, {{ claim_ref }}, {{ floor }}, {{ price }}, {{ manager }}, {{ insurer }}.
 * Вид `request` — не письмо, а фраза доп. запроса поставщику (17.11.2026, `Offers\ExtraRequest`): галка `name`, фраза `body`
 * после «Просьба …», порядок `position`, варианты `{{ city }}` — `choices`, `attach = payment` — PDF оплаты во вложении.
 */
#[Fillable(['name', 'scope', 'subject', 'body', 'intent', 'attach', 'kind', 'position', 'choices', 'interest'])]
class Template extends Model implements HasMedia
{
    use FastAttributes, InteractsWithMedia;

    /**
     * Постоянные файлы письма (23.11.2026, Совкомбанк: «пришлите доверенность на представителя») — доверенность к письму о вывозе
     * (`Logistics\PickupLetters::files`) и любые другие: окно письма кладёт их во вложения. Загружают в редакторе шаблона.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('files')->useDisk('private');
    }

    protected $table = 'mail_templates';

    protected function casts(): array
    {
        return ['scope' => Scope::class, 'choices' => 'array'];
    }

    /** Письмо — всё, что не доп. запрос: пилюли «Шаблон» нового письма, письмо этапа, «сироты» `vendors:refill`. */
    public const LETTER = 'letter';

    public const REQUEST = 'request';

    /** Доп. запрос в письме «Выражаем интерес…» (`interest`, 28.12.2026): в списке / ещё и отмечен сразу; пусто — там его нет. */
    public const INTEREST = ['list' => 'В списке', 'on' => 'Отмечен сразу'];

    /** Доп. запрос прикладывает PDF оплаты (`PaymentProofPdf`), если он есть и ещё не уходил по этой машине. */
    public const PAY_PROOF = 'payment';

    /** Письмо поставщику по продаже (Совкомбанк, 23.11.2026): подписанный договор (`SignedContractPdf`) во вложении. */
    public const SALE_DOCS = 'saledocs';

    /** Письмо о вывозе с актом (`Logistics\PickupLetters`): акт и соглашение, приложенные к машине с созвона. */
    public const PICKUP_ACT = 'pickact';

    /** Письмо о дне вывоза (`Logistics\PickupLetters`): только метка — по ней шаблон и находят, название правят свободно. */
    public const PICKUP_DATE = 'pickdate';

    /** Куда слать оригиналы (`originalsAddress`): метка — шаблон переименуют или поправят, а прежний адрес не вернётся. */
    public const ORIGINALS = 'origaddr';

    /**
     * Сообщение менеджеру из письма поставщика (01.12.2026, владелец: в «Сообщение менеджеру» вставал текст письма — «каждый раз
     * приходится стирать, ещё и бэкспейсом — пытка»; «наш текст по шаблону»): вид шаблона, какой именно — меткой в `attach`
     * (`MANAGER_TEXTS`), правится в «Настройки → Шаблоны», группа «Сообщения менеджеру». Без «вы» (владелец).
     */
    public const MANAGER = 'manager';

    /** Метка → [название, текст по умолчанию]. `Offers\Disclosures::draft` берёт его вместо текста письма. */
    public const MANAGER_TEXTS = [
        'invoice' => ['Счёт поставщика', 'Счёт на оплату от {{ insurer }} во вложении. После оплаты нужно будет приложить документ об оплате'],
        'contract' => ['Договор готов', 'Договор готов к подписанию. Адрес: {{ signing_place }}. С собой нужен паспорт покупателя или нотариальная доверенность'],
    ];

    /** Вложения писем CRM, что ставит маршрут: по ним письмо и находят, правка текста их не снимает, удалить шаблон нельзя. */
    public const ROUTE_ATTACH = [self::SALE_DOCS, self::PICKUP_ACT, self::PICKUP_DATE, self::ORIGINALS];

    public function scopeLetters($query)
    {
        return $query->where('kind', self::LETTER);
    }

    /** Сообщения менеджеру в порядке `MANAGER_TEXTS`. */
    public function scopeForManager($query)
    {
        return $query->where('kind', self::MANAGER)->orderBy('id');
    }

    public function isManager(): bool
    {
        return $this->kind === self::MANAGER;
    }

    /** Шаблон сообщения менеджеру по метке: заводится миграцией, стёрли из базы — заводится заново текстом по умолчанию. */
    public static function manager(string $key): self
    {
        [$name, $body] = self::MANAGER_TEXTS[$key];

        return self::firstOrCreate(['kind' => self::MANAGER, 'attach' => $key], ['scope' => Scope::Offers, 'name' => $name, 'body' => $body]);
    }

    /** Доп. запросы поставщику в порядке фраз письма. */
    public function scopeRequests($query)
    {
        return $query->where('scope', Scope::Offers)->where('kind', self::REQUEST)->orderByRaw('position nulls last')->orderBy('id');
    }

    public function isRequest(): bool
    {
        return $this->kind === self::REQUEST;
    }

    public const PLACEHOLDERS = ['number', 'car', 'vin', 'claim_ref', 'floor', 'price', 'manager', 'insurer', 'today', 'buyer', 'commission_no', 'payment',
        'pickup_at', 'pickup_place', 'driver', 'picked_at'];

    public const PARK_PLACEHOLDERS = ['ref', 'car', 'vin', 'plate', 'yard', 'address', 'date', 'days', 'damages', 'client', 'today', 'pickup_link', 'dropoff_link', 'car_plate', 'bringer', 'buyer_name', 'pickup_date',
        'month', 'count', 'invoice', 'sum', 'seller'];

    /** Письма стоянки по делу: приём, выдача, отказ от получения, счёт. Заводятся при первом обращении, дальше правятся руками. */
    public const PARK = [
        'intake' => ['Приём на парковку', 'Принято на хранение: {{ car }}, {{ ref }}',
            "Добрый день.\n\nТС {{ car }}, VIN {{ vin }}, госномер {{ plate }} принято на хранение {{ date }} на парковку «{{ yard }}» ({{ address }}).\nПовреждения: {{ damages }}.\n\nАкт приёма и фото во вложении."],
        'release' => ['Выдача с парковки', 'Выдано с парковки: {{ car }}, {{ ref }}',
            // Как Сергей писал руками (06.11.2026, владелец: без приветствия и «С уважением, ООО «ПРАЙМ»»): ответом в ветку заявки,
            // машина и так в теме.
            'Направляю Вам закрывающие документы по выданному ТС.'],
        'refusal' => ['Отказ от получения', 'Отказ от получения: {{ car }}, {{ ref }}',
            "Добрый день.\n\nПолучатель ТС {{ car }}, VIN {{ vin }}, госномер {{ plate }} осмотрел ТС {{ today }} и от получения отказался.\nАкт осмотра с замечаниями и фото во вложении. ТС остаётся на хранении."],
        // Анкеты и QR (21.12.2026, тексты владельца): ссылку шлём сами ответом на заявку на приём (собственнику) и на
        // «продано» (покупателю); заполнили — страховой только ФИО и просьба подтвердить. «Не тот человек» — новая ссылка.
        'dropoff-link' => ['Ссылка для собственника', 'Анкета собственника: {{ car }}, {{ ref }}',
            "Добрый день.\n\nЗаявка получена. Для постановки ТС на стоянку собственнику необходимо заполнить форму по ссылке:\n{{ dropoff_link }}\n\nПросьба передать ссылку собственнику."],
        'dropoff-check' => ['Собственник заполнил анкету', 'Анкета собственника заполнена: {{ car }}, {{ ref }}',
            "Добрый день.\n\nФорма по ТС {{ car_plate }} заполнена.\n{{ bringer }}\n\nПросьба подтвердить корректность данных."],
        'dropoff-relink' => ['Новая ссылка для собственника', 'Анкета собственника: {{ car }}, {{ ref }}',
            "Добрый день.\n\nПрежняя ссылка отключена, данные из формы удалены. Новая ссылка:\n{{ dropoff_link }}\n\nПросьба передать её собственнику."],
        'pickup-link' => ['Ссылка для покупателя', 'Анкета покупателя: {{ car }}, {{ ref }}',
            "Добрый день.\n\nДля выдачи ТС необходимо заполнить форму по ссылке:\n{{ pickup_link }}\n\nПросьба передать ссылку покупателю."],
        'buyer-check' => ['Подтверждение покупателя', 'Анкета покупателя заполнена: {{ car }}, {{ ref }}',
            "Добрый день.\n\nФорма по ТС {{ car_plate }} заполнена.\nТС заберёт {{ buyer_name }}.\n\nПросьба подтвердить корректность данных."],
        'pickup-relink' => ['Новая ссылка для покупателя', 'Анкета покупателя: {{ car }}, {{ ref }}',
            "Добрый день.\n\nПрежняя ссылка отключена, данные из формы удалены. Новая ссылка:\n{{ pickup_link }}\n\nПросьба передать её покупателю."],
        'invoice' => ['Счёт за хранение', 'Счёт за хранение: {{ car }}, {{ ref }}',
            "Добрый день.\n\nНаправляем счёт и акт оказанных услуг за хранение ТС {{ car }}, VIN {{ vin }}, госномер {{ plate }}."],
        // Счёт-реестр за месяц (08.10.2026): одно письмо в бухгалтерию со счётом и актом, машины — в реестре акта.
        'registry' => ['Счёт за хранение по реестру', 'Счёт за хранение за {{ month }}: {{ count }} ТС',
            "Добрый день.\n\nНаправляем счёт {{ invoice }} на {{ sum }} и акт оказанных услуг хранения за {{ month }} с реестром транспортных средств ({{ count }} ТС)."],
        // «Отправить» спрашивает, что отправить (09.11.2026, владелец: «счёт и акт, или только счёт, или только акт»): своё
        // письмо на каждый случай, без слов о том, чего во вложении нет.
        'invoice-act' => ['Акт хранения', 'Акт оказанных услуг: {{ car }}, {{ ref }}',
            "Добрый день.\n\nНаправляем акт оказанных услуг за хранение ТС {{ car }}, VIN {{ vin }}, госномер {{ plate }}."],
        'invoice-bill' => ['Счёт за хранение без акта', 'Счёт за хранение: {{ car }}, {{ ref }}',
            "Добрый день.\n\nНаправляем счёт за хранение ТС {{ car }}, VIN {{ vin }}, госномер {{ plate }}."],
        'registry-act' => ['Акт хранения по реестру', 'Акт оказанных услуг хранения за {{ month }}: {{ count }} ТС',
            "Добрый день.\n\nНаправляем акт оказанных услуг хранения за {{ month }} с реестром транспортных средств ({{ count }} ТС)."],
        'registry-bill' => ['Счёт по реестру без акта', 'Счёт за хранение за {{ month }}: {{ count }} ТС',
            "Добрый день.\n\nНаправляем счёт {{ invoice }} на {{ sum }} за хранение за {{ month }} ({{ count }} ТС)."],
        // На сверку (09.11.2026, владелец: «первично — „Направляем Вам на сверку отчет-акт за октябрь 2026“, финальную — другой
        // текст, пусть спрашивает»): документ не фиксируется, письмо — его текстом.
        'registry-review' => ['Сверка: счёт и акт по реестру', 'Стоянка {{ seller }} счёт и отчет-акт за {{ month }} на сверку',
            "Добрый день.\nНаправляем Вам на сверку счёт и отчет-акт за {{ month }}."],
        'registry-review-act' => ['Сверка: акт по реестру', 'Стоянка {{ seller }} отчет-акт за {{ month }} на сверку',
            "Добрый день.\nНаправляем Вам на сверку отчет-акт за {{ month }}."],
        'registry-review-bill' => ['Сверка: счёт по реестру', 'Стоянка {{ seller }} счёт за {{ month }} на сверку',
            "Добрый день.\nНаправляем Вам на сверку счёт за {{ month }}."],
        // Бухгалтеру на УПД (04.12.2026, владелец; раньше Сергей писал руками: «Просьба сделать счета-фактуры для данных актов и
        // счетов по оплате услуг стоянки ООО «ПРАЙМ»»): наш счёт и отчёт-акт вложениями, ответ — УПД, его отправляют страховой.
        'accountant' => ['Бухгалтеру: счета-фактуры', 'Счета фактуры {{ seller }}',
            "Добрый день.\nПросьба сделать счета-фактуры для данных актов и счетов по оплате услуг стоянки {{ seller }}."],
        // УПД бухгалтера — страховой («УПД готов» → «Отправить страховой», 04.12.2026).
        'registry-upd' => ['УПД, счёт и акт по реестру', 'Стоянка {{ seller }} УПД, счёт и отчет-акт за {{ month }}',
            "Добрый день.\nНаправляем УПД, счёт {{ invoice }} на {{ sum }} и отчет-акт оказанных услуг хранения за {{ month }}. Оригиналы передадим."],
        'invoice-review' => ['Сверка: счёт и акт по ТС', 'На сверку: {{ car }}, {{ ref }}',
            "Добрый день.\nНаправляем Вам на сверку счёт и акт за хранение ТС {{ car }}, VIN {{ vin }}, госномер {{ plate }}."],
        'invoice-review-act' => ['Сверка: акт по ТС', 'На сверку: {{ car }}, {{ ref }}',
            "Добрый день.\nНаправляем Вам на сверку акт за хранение ТС {{ car }}, VIN {{ vin }}, госномер {{ plate }}."],
        'invoice-review-bill' => ['Сверка: счёт по ТС', 'На сверку: {{ car }}, {{ ref }}',
            "Добрый день.\nНаправляем Вам на сверку счёт за хранение ТС {{ car }}, VIN {{ vin }}, госномер {{ plate }}."],
    ];

    /** Что уходит письмом с документом месяца (`MailController` `?send=`): счёт и акт, только акт, только счёт. */
    public const SENDS = ['both' => '', 'act' => '-act', 'invoice' => '-bill'];

    /**
     * Что шаблон ответа парковки прикладывает сам: акт и кадры приёма (`MailController::actFiles`). К письмам о выдаче —
     * ничего (06.11.2026, владелец: «фото к письму не нужны, ничего не подтягивать» — уходили пачки webp): сканы кладут сами.
     */
    public const ATTACH = ['intake' => 'Акт и фото приёма'];

    /**
     * Готовые ответы парковки в окне ответа (02.11.2026): все её шаблоны, кроме писем шагов (`PARK` — приём, выдача, счёт
     * и прочие заводят свои окна), подходящий по смыслу письма — первым. Свои Сергей заводит в «Шаблонах» парковки.
     *
     * @return Collection<int, self>
     */
    public static function replies(?string $intent): Collection
    {
        return self::where('scope', Scope::Park)->whereNotIn('name', self::steps())->orderBy('id')->get()
            ->sortBy(fn (self $t) => $intent && $t->intent === $intent ? 0 : 1)->values();
    }

    /** Письма шагов парковки — `park()` находит их по названию, поэтому имя у них не меняется (прежние «…со стоянки» —
     * задвоенные копии от переименования 22.09.2026 — сняты миграцией `park_templates_dedupe`). */
    public static function steps(): array
    {
        return array_column(self::PARK, 0);
    }

    /** Письмо шага: правится текст, но не название и не удаляется (иначе `park()` заведёт его заново, а правка потеряется). */
    public function isStep(): bool
    {
        return $this->exists && $this->scope === Scope::Park && in_array($this->getOriginal('name'), self::steps(), true);
    }

    public static function park(string $key): self
    {
        [$name, $subject, $body] = self::PARK[$key];

        return self::firstOrCreate(['scope' => Scope::Park, 'name' => $name], ['subject' => $subject, 'body' => $body]);
    }

    /**
     * Заявка поставщику на выкуп пачкой (Каркаде, 09.10.2026): список — файлом во вложении (`SupplierRequest`). Шаблон
     * заводится при первой заявке, дальше правится в настройках почты.
     */
    public static function supplierRequest(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: заявка на выкуп'], [
            'subject' => 'Заявка на выкуп, {{ count }} ТС',
            'body' => "Здравствуйте!\n\nНаправляем заявку на выкуп {{ count }} ТС, список во вложении.",
        ]);
    }

    /**
     * «Не актуально» поставщику (19.11.2026, начальник): после отказа менеджера машину никто не подтвердил — `LapseRefused` пишет
     * поставщику ответом в его ветку. Заводится при первом письме, дальше правится в настройках почты.
     * «Готовы рассмотреть повторно в случае уценки» — 06.12.2026, начальник.
     */
    public static function notActual(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: не актуально'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Добрый день.\n\nПокупка ТС {{ car }} (VIN {{ vin }}, № убытка {{ claim_ref }}) для нас не актуальна.\n\nГотовы рассмотреть повторно в случае уценки. Спасибо.",
        ]);
    }

    /**
     * Поставщику: передать на аукцион (27.11.2026, владелец: «когда передают на аукцион — чтобы письмо уходило само»; текст — как
     * пишут руками в ветку Совкомбанка: «Добрый день, прошу передать на аукцион»). Ответом в его ветку (`TellSupplierAuction`),
     * заводится при первой передаче, дальше правится в настройках почты.
     */
    public static function toAuction(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: передать на аукцион'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Добрый день!\n\nПрошу передать на аукцион.",
        ]);
    }

    /**
     * Поставщику: не передавать на аукцион (07.12.2026, владелец: «отменить аукцион с возможностью при желании сразу написать в Совком
     * письмо об этом»): строка шторки «Отменить аукцион…» (`UndoAuctionTransfer`) открывает окно письма ответом в его ветку; само не
     * уходит. Заводится при первом показе, дальше правится в настройках почты.
     */
    public static function notToAuction(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: не передавать на аукцион'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Добрый день!\n\nПрошу не передавать на аукцион {{ car }} (VIN {{ vin }}, № убытка {{ claim_ref }}): передали по ошибке, ТС реализуем мы.",
        ]);
    }

    /**
     * Время поставщика покупателю не подходит (01.12.2026, `DeclineSigningSlots`, `Signing::letterTemplate`): «предложите другое время».
     * Заводится при первом таком письме, дальше правится в настройках почты.
     */
    public static function otherTime(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: предложите другое время'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Здравствуйте!\n\nВремя {{ signing_declined }} покупателю не подходит. Предложите, пожалуйста, другое время для подписания договора купли-продажи {{ car }}, VIN {{ vin }} ({{ claim_ref }}).",
        ]);
    }

    /**
     * Менеджер назвал день, а не время (01.12.2026, владелец: «сначала спрашиваем у менеджера дату, потом страховую — есть ли в этот
     * день время»): «есть ли свободное время …» (`Signing::letterTemplate`). Заводится при первом таком письме, дальше правится в настройках почты.
     */
    public static function askTime(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: есть ли время для подписания'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Здравствуйте!\n\nПодскажите, пожалуйста, есть ли свободное время для подписания договора купли-продажи {{ signing_when }}? {{ car }}, VIN {{ vin }} ({{ claim_ref }}).",
        ]);
    }

    /**
     * Напоминания поставщику (30.11.2026, владелец: «ждём счёт — кнопка „Напомнить поставщику“, и каждый рабочий день в 12:00 само»;
     * текст — его): ответом в ветку письма шага (`Actions\NudgeSupplier`, `Offers\SupplierNudge`). Заводятся при первом напоминании,
     * дальше правятся в настройках почты.
     */
    public static function askInvoice(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: напомнить про счёт'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Здравствуйте!\n\nПросьба отправить счёт",
        ]);
    }

    /** Поставщик присылает договор вместо счёта (ИНСАЙТ, 02.12.2026, `SupplierNudge` `contract`). */
    public static function askContract(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: напомнить про договор'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Здравствуйте!\n\nПросьба прислать договор",
        ]);
    }

    public static function askPaymentConfirm(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: подтвердить оплату'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Здравствуйте!\n\nПросьба подтвердить оплату",
        ]);
    }

    /**
     * Переключились на другие реквизиты, когда письмо с прежними уже ушло (07.11.2026, владелец: «напишем в страховую: сори,
     * перевыставьте вот на эти реквизиты, а не на те», `TakeParallel`): шаг «Письмо с реквизитами» берёт этот шаблон вместо
     * своего, пока у сделки `reissue_at`. Тема — как у шаблона шага. Заводится при первом переключении,
     * дальше правится в настройках почты.
     */
    /**
     * Новый документ об оплате поставщику (18.12.2026, `AddPaymentProof`): ответом в его ветку, во вложении только доложенный лист —
     * прежний чек поставщик уже видел. Правится в настройках почты.
     */
    public static function newProof(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: новый документ об оплате'], [
            'subject' => '{{ claim_ref }}',
            'body' => "Здравствуйте!\n\nНаправляем новый документ об оплате за {{ car }} ({{ claim_ref }}), во вложении.",
        ]);
    }

    /**
     * Куда слать оригиналы (27.12.2026, готовый ответ на «по какому адресу направить оригиналы?», `Offers\LetterAnswer`): адрес — из письма
     * Алины от 25.12, правится в настройках почты.
     */
    public static function originalsAddress(): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'attach' => self::ORIGINALS], [
            'name' => 'Поставщику: адрес для оригиналов',
            'subject' => '{{ claim_ref }}',
            'body' => "Добрый день!\n\nОригиналы документов просим направить СДЭК: Москва, проезд Черепановых, 32, получатель Чекалов Владимир Александрович.",
        ]);
    }

    public static function reissue(?self $base = null): self
    {
        return self::firstOrCreate(['scope' => Scope::Offers, 'name' => 'Поставщику: перевыставить счёт'], [
            'subject' => $base?->subject ?: '{{ claim_ref }}',
            'body' => "Здравствуйте!\n\nПросим перевыставить счёт на {{ car }}, VIN {{ vin }} ({{ claim_ref }}) на новые реквизиты:\n\n{{ buyer }}\n\nПрежний счёт, если уже выставлен, просим аннулировать.",
        ]);
    }

    /** Текст шаблона письмом: абзацы по пустой строке, строки — переносом, ссылки — ссылками. */
    public static function html(string $text): string
    {
        $paragraphs = preg_split('/\R{2,}/u', trim($text)) ?: [];

        return implode('', array_map(function ($p) {
            $lines = array_map(fn ($l) => preg_replace('~(https?://\S+)~u', '<a href="$1">$1</a>', e($l)), preg_split('/\R/u', $p) ?: []);

            return '<div>'.implode('<br>', $lines).'</div><div><br></div>';
        }, $paragraphs));
    }

    public function stages(): HasMany
    {
        return $this->hasMany(Stage::class, 'template_id');
    }

    public function render(array $values): array
    {
        $map = [];
        foreach ($values as $key => $value) {
            $map['{{ '.$key.' }}'] = $map['{{'.$key.'}}'] = (string) $value;
        }

        return ['subject' => strtr(self::dropEmpty((string) $this->subject, $values), $map), 'body' => strtr(self::dropEmpty((string) $this->body, $values), $map)];
    }

    /** Коды машины с подписью перед ними в тексте шаблона: пустой код уходит вместе с подписью. */
    private const LABELS = ['vin' => 'VIN', 'plate' => 'гос\.? ?номер', 'sts' => 'СТС', 'pts' => 'ПТС', 'claim_ref' => '№ убытка', 'address' => 'по адресу'];

    /**
     * Пустой код уходит со своей подписью (17.10.2026, прогон): «…Ford Kuga, VIN (ПРОГОН-Т-2) за…» — у машины без VIN
     * в письме поставщику оставалось голое «VIN», у ТС парковки без номера — «госномер ,». Подписанные коды (`LABELS`) —
     * «, VIN {{ vin }}», любой пустой в скобках — « ({{ claim_ref }})». Шаблон правят админы, поэтому чистим при подстановке.
     */
    private static function dropEmpty(string $text, array $values): string
    {
        foreach ($values as $key => $value) {
            if (filled($value) || ! is_string($key)) {
                continue;
            }
            $tag = '\{\{ ?'.preg_quote($key, '/').' ?\}\}';
            $text = (string) preg_replace('/[ \t]*\('.$tag.'\)/u', '', $text);
            // Платёжки в выписке ещё нет — «оплачено 1 070 000 ₽.»; кто забирает неизвестно — без этой фразы (23.11.2026).
            if ($key === 'payment') {
                $text = (string) preg_replace('/[ \t]*'.$tag.'/u', '', $text);
            }
            // Адреса подписания нет ни в письме, ни у вендора — без фразы «Адрес: …» (сообщение менеджеру «договор готов»).
            if ($key === 'signing_place') {
                $text = (string) preg_replace('/[^.!?\n]*'.$tag.'[^.!?\n]*[.!?]?/u', '', $text);
            }
            if ($key === 'driver') {
                $text = (string) preg_replace('/[^.!?\n]*'.$tag.'[^.!?\n]*[.!?]?[ \t]*/u', '', $text);
            }
            if (isset(self::LABELS[$key])) {
                $text = (string) preg_replace('/,?[ \t]*'.self::LABELS[$key].':?[ \t]*'.$tag.'/iu', '', $text);
                // Подпись первой в скобках (03.12.2026, «не актуально»: «(VIN {{ vin }}, № убытка …)» без VIN давало «(, № убытка»).
                $text = (string) preg_replace(['/\([ \t]*,[ \t]*/u', '/[ \t]*\([ \t]*\)/u'], ['(', ''], $text);
            }
        }

        return $text;
    }
}

<?php

namespace App\Mail;

use App\Mail\Chains\NodeTitle;
use App\Offers\Offer;
use App\Park\City;
use App\Support\Ago;
use App\Support\Plural;
use App\Support\Surface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Строка списка неразобранных писем (`Unhandled`): окну и странице `/letters` — письма и кнопки, пушу и Telegram — `line`. */
final class UnhandledRow
{
    private const LETTER = ['messages.account', 'messages.thread', 'messages.attachments', 'messages.addresses', 'messages.author'];

    private function __construct(
        public readonly string $kind,
        public readonly int $id,
        public readonly Carbon $at,
        public readonly ?Thread $thread = null,
        public readonly ?Message $message = null,
        public readonly ?Candidate $candidate = null,
        public readonly ?Offer $offer = null,
        public readonly ?Account $account = null,
        public readonly int $count = 0,
    ) {}

    /** @param list<array{kind: string, id: int, at: int}> $items @return Collection<int, self> пропавшее за это время — без строки */
    public static function of(array $items): Collection
    {
        return City::unscoped(function () use ($items) {
            $ids = collect($items)->groupBy('kind')->map(fn ($rows) => $rows->pluck('id')->all());
            $threads = Thread::with(['account', 'candidate', ...self::LETTER])->findMany($ids->get('letter', []))->keyBy('id');
            $candidates = Candidate::with(self::LETTER)->findMany($ids->get('chain', []))->keyBy('id');
            $messages = Message::with(['account', 'attachments', 'addresses', 'author', 'thread.account', 'thread.offer', 'thread.vehicle', 'thread.candidate'])
                ->findMany([...$ids->get('foreign', []), ...$ids->get('stuck', [])])->keyBy('id');
            $offers = Offer::findMany($ids->get('draft', []))->keyBy('id');
            $accounts = Account::findMany([...$ids->get('box', []), ...$ids->get('spam', [])])->keyBy('id');

            return collect($items)->map(function (array $i) use ($threads, $candidates, $messages, $offers, $accounts) {
                $at = Carbon::createFromTimestamp($i['at'], config('app.timezone'));
                $last = fn ($of) => $of?->messages->where('direction', Direction::In)->sortBy('date_at')->last() ?? $of?->messages->last();

                return match ($i['kind']) {
                    'letter' => ($t = $threads->get($i['id'])) ? new self('letter', $t->id, $at, thread: $t, message: $last($t), candidate: $t->candidate?->state === CandidateState::New ? $t->candidate : null) : null,
                    'chain' => ($c = $candidates->get($i['id'])) ? new self('chain', $c->id, $at, message: $m = $last($c), thread: $m?->thread, candidate: $c) : null,
                    'foreign', 'stuck' => ($m = $messages->get($i['id'])) ? new self($i['kind'], $m->id, $at, thread: $m->thread, message: $m) : null,
                    'draft' => ($o = $offers->get($i['id'])) ? new self('draft', $o->id, $at, offer: $o) : null,
                    'box', 'spam' => ($a = $accounts->get($i['id'])) ? new self($i['kind'], $a->id, $at, account: $a, count: SpamRescue::wave($a->id)['count'] ?? 0) : null,
                };
            })->filter()->values();
        });
    }

    public function park(): bool
    {
        return ($this->thread?->account ?? $this->message?->account ?? $this->account)?->scope === Scope::Park;
    }

    /** Заголовок строки: тема письма, ТС черновика или что с ящиком. */
    public function title(): string
    {
        return match ($this->kind) {
            'draft' => $this->offer->titleWithYear(),
            'box' => $this->account->email.' не обновляется',
            'spam' => $this->count.' '.Plural::of($this->count, ['письмо', 'письма', 'писем']).' в «Спаме» '.$this->account->email,
            default => Topic::clean($this->message?->subject) ?: 'Без темы',
        };
    }

    /** Почему кричит, когда по самому письму не видно. */
    public function why(): ?string
    {
        return match ($this->kind) {
            'foreign' => 'Письмо лежит у '.($this->car()?->titleWithYear() ?? 'другой ТС').', а номера из него в системе нет',
            'chain' => 'Письмо лежит у другой ТС, эта не заведена',
            'stuck' => 'Письмо не прочиталось',
            'draft' => 'Черновик из писем, '.($this->offer->unsorted_why ?: 'не разобран'),
            'box' => 'Последние письма '.Ago::at($this->at, true),
            default => null,
        };
    }

    public function car(): mixed
    {
        return $this->thread?->offer ?? $this->thread?->vehicle;
    }

    /** Письма, что читаются на месте. */
    public function messages(): Collection
    {
        return match ($this->kind) {
            'letter' => $this->thread->messages,
            'chain' => $this->candidate->messages,
            'foreign', 'stuck' => collect([$this->message]),
            default => collect(),
        };
    }

    /** Строка пуша и Telegram: кто и тема; у черновика и ящика — что случилось. */
    public function line(): string
    {
        return match ($this->kind) {
            'draft' => $this->title().', '.mb_strtolower(mb_substr($this->why(), 0, 1)).mb_substr($this->why(), 1),
            'box', 'spam' => $this->title(),
            default => ($this->message ? NodeTitle::who($this->message).', ' : '').$this->title(),
        };
    }

    /** Куда идти заводить: письмо — своей почтой, на её хосте. */
    public function base(): string
    {
        return $this->park() ? Surface::Park->url('/mail') : Surface::Crm->url('/work/mail');
    }

    /** «Завести»: цепочка — своей дверью, письмо без цепочки — черновиком или заявкой из него. @return array{method: string, url: string} */
    public function enroll(): array
    {
        return match (true) {
            $this->candidate && $this->park() => ['method' => 'get', 'url' => Surface::Park->url('/requests/new?candidate='.$this->candidate->id)],
            (bool) $this->candidate => ['method' => 'post', 'url' => Surface::Crm->url('/offers/from-mail/'.$this->candidate->id.'/create')],
            default => ['method' => 'post', 'url' => $this->base().'/'.$this->thread->id.'/candidate'],
        };
    }
}

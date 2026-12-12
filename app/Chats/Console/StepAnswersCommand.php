<?php

namespace App\Chats\Console;

use App\Chats\AuthorKind;
use App\Chats\Chat;
use App\Chats\Message;
use App\Chats\StepAsk;
use App\Workflow\Requirement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Прежние ответы на вопрос шага — сообщениями (12.12.2026, владелец по чату Chery: под вопросами висели «✓ «Связался с владельцем»
 * 24.11» и «✓ Шаг пройден» — «я же просил не галочками, а сообщениями от того, кто это сделал»). До 03.12.2026 ответ кнопкой писался
 * строкой под вопросом, закрытое системой — до 12.12.2026; строки больше нет, и такие вопросы остались бы без ответа.
 *
 * Кто и что — `StepAsk::reply` (одна дверь с ответом сейчас). То же сказано рядом действием без цитаты («Автомобиль забрал» гаража) —
 * оно и становится ответом. Иначе ответ встаёт в ленту **на своё время** (`done_at`): номера (`seq`) более поздних сообщений, цитаты на
 * них и прочитанное сдвигаются на один под замком чата. Тихо: ни пушей, ни непрочитанных,
 * ни живых событий — это прошлое. Без `--apply` — только список.
 */
final class StepAnswersCommand extends Command
{
    protected $signature = 'chats:step-answers {--apply : записать} {--chat= : только этот чат}';

    protected $description = 'Ответы на вопросы шага без ответа в чате — сообщениями на своё время';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $questions = Message::query()->whereNotNull('requirement_id')->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('ask')->orWhere('ask', '!=', 'answer'))
            ->whereHas('chat', fn ($q) => $q->whereNotNull('offer_id')->whereNotNull('user_id')->whereNull('manager_id'))
            ->when($this->option('chat'), fn ($q, $chat) => $q->where('chat_id', (int) $chat))
            ->orderBy('id')->get()
            // Напоминали — тот же вопрос несколько раз; отвечаем на последний.
            ->groupBy(fn (Message $m) => $m->chat_id.':'.$m->requirement_id)->map->last();
        $linked = $inserted = $silent = 0;
        foreach ($questions as $q) {
            // Номер свежий: вставка выше в том же чате сдвинула его.
            $q->refresh();
            $r = Requirement::with(['user', 'deal'])->find($q->requirement_id);
            if (! $r?->done_at || StepAsk::answerOf($q)) {
                continue;
            }
            $chat = Chat::find($q->chat_id);
            if ($chat->user_id !== $r->user_id) {
                continue;
            }
            $reply = StepAsk::reply($r);
            if (! $reply || $this->paidSaid($q, $r, $reply)) {
                $silent++;

                continue;
            }
            $twin = Message::where('chat_id', $q->chat_id)->where('seq', '>', $q->seq)->whereNull('deleted_at')->whereNull('reply_to')
                ->where('author_id', $reply['author']?->id)->where('text', $reply['text'])
                ->whereBetween('created_at', [$r->done_at->copy()->subMinutes(3), $r->done_at->copy()->addMinutes(3)])->first();
            $this->line(sprintf('чат %d, вопрос %d «%s» → %s%s «%s» %s', $q->chat_id, $q->seq, mb_strimwidth(strtok((string) $q->text, "\n"), 0, 40, '…'),
                $twin ? 'связать с '.$twin->seq.', ' : '', $reply['author']?->name ?? 'площадка', $reply['text'], $r->done_at->format('d.m H:i')));
            if (! $apply) {
                $twin ? $linked++ : $inserted++;

                continue;
            }
            if ($twin) {
                $twin->update(['ask' => 'answer', 'reply_to' => $q->seq]);
                $linked++;

                continue;
            }
            $this->insert($q, $r, $reply);
            $inserted++;
        }
        $this->info(($apply ? 'Записано' : 'Будет').": связать {$linked}, вставить {$inserted}; молчим {$silent}");

        return self::SUCCESS;
    }

    /** Оплату по выписке площадка уже назвала («Оплата получена: …» на просьбу оплатить) — второй раз не пишем. */
    private function paidSaid(Message $q, Requirement $r, array $reply): bool
    {
        return $reply['text'] === 'Оплата получена' && Message::where('chat_id', $q->chat_id)->whereNull('author_id')->where('text', 'like', 'Оплата получена%')
            ->whereBetween('created_at', [$r->done_at->copy()->subMinutes(10), $r->done_at->copy()->addMinutes(10)])->exists();
    }

    /** @param  array{author: ?\App\Users\User, text: string, system: bool, staff: bool}  $reply */
    private function insert(Message $q, Requirement $r, array $reply): void
    {
        DB::transaction(function () use ($q, $r, $reply) {
            $chat = Chat::whereKey($q->chat_id)->lockForUpdate()->firstOrFail();
            $q->refresh();
            if (StepAsk::answerOf($q)) {
                return;
            }
            $at = $r->done_at->copy()->startOfSecond();
            // Место — перед первым сообщением не раньше ответа, но после вопроса: в ту же секунду ответ раньше — следующий вопрос
            // шага появляется из-за него.
            $pos = (int) (Message::where('chat_id', $chat->id)->where('seq', '>', $q->seq)->where('created_at', '>=', $at)->min('seq') ?: $chat->messages_count + 1);
            if ($pos <= $chat->messages_count) {
                DB::table('chat_messages')->where('chat_id', $chat->id)->where('seq', '>=', $pos)->update(['seq' => DB::raw('-seq')]);
                DB::table('chat_messages')->where('chat_id', $chat->id)->where('seq', '<', 0)->update(['seq' => DB::raw('1 - seq')]);
                DB::table('chat_messages')->where('chat_id', $chat->id)->where('reply_to', '>=', $pos)->update(['reply_to' => DB::raw('reply_to + 1')]);
            }
            $author = $reply['author'];
            $kind = $reply['system'] || $reply['staff'] || ($author && $chat->isCounterpart($author)) ? AuthorKind::Staff : AuthorKind::Participant;
            DB::table('chat_messages')->insert(['chat_id' => $chat->id, 'seq' => $pos, 'author_id' => $author?->id, 'author_kind' => $kind->value,
                'text' => $reply['text'], 'created_at' => $at, 'reply_to' => $q->seq, 'ask' => 'answer']);
            // Прочитанное до места вставки — и она прочитана: это прошлое, непрочитанных не прибавляем.
            $chat->forceFill([
                'messages_count' => $chat->messages_count + 1,
                'read_seq_user' => $chat->read_seq_user >= $pos - 1 ? $chat->read_seq_user + 1 : $chat->read_seq_user,
                'read_seq_staff' => $chat->read_seq_staff >= $pos - 1 ? $chat->read_seq_staff + 1 : $chat->read_seq_staff,
            ])->saveQuietly();
        });
    }
}

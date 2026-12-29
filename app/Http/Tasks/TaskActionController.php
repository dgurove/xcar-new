<?php

namespace App\Http\Tasks;

use App\Offers\OfferNumber;
use App\Tasks\Actions\CancelTask;
use App\Tasks\Actions\CreateTask;
use App\Tasks\Actions\FinishTask;
use App\Tasks\Actions\PassTask;
use App\Tasks\Actions\SnoozeTask;
use App\Tasks\Owners;
use App\Tasks\Task;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Делегирование (13.12.2026): «Передать…» — задачу другому (свою — любой сотрудник, чужую — админ), «Поручить» — задача руками
 * (текст, кому, срок), «Готово» и «Отменить» у поручения, «Отложить…» с причиной. Системную закрыть руками нельзя: она уходит сама, когда дело сделано.
 */
final class TaskActionController
{
    public function create(Request $request, CreateTask $create)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:240'],
            'note' => ['nullable', 'string', 'max:2000'],
            'users' => ['required', 'array', 'min:1', 'max:1'],
            'users.*' => ['integer'],
            'due_at' => ['nullable', 'date'],
            'offer' => ['nullable', 'string', 'max:32'],
        ], ['title.required' => 'Что сделать', 'users.required' => 'Кому поставить задачу', 'users.min' => 'Кому поставить задачу', 'users.max' => 'Ответственный один']);
        $users = array_values(array_intersect(array_map('intval', $data['users']), Owners::staffIds()));
        if (! $users) {
            return back()->withErrors(['users' => 'Кому поставить задачу'])->withInput();
        }
        $offer = ! empty($data['offer']) ? OfferNumber::find($data['offer']) : null;
        $create($request->user(), $data['title'], $users, isset($data['due_at']) ? Carbon::parse($data['due_at']) : null, $data['note'] ?? null, $offer);

        return back()->with('toast', count($users) > 1 ? 'Задача поставлена' : 'Задача поставлена: '.\App\Users\User::find($users[0])?->shortName());
    }

    /**
     * «Ответить по факту (N)» (27.12.2026, `Offers\FactReplies`): отмеченным письмам — факт из системы, каждому в свою ветку. Текст считает
     * сервер в момент отправки; факта уже нет или ответили — письмо пропускается, остальные уходят.
     */
    public function letters(Request $request, \App\Offers\Actions\AnswerLetter $answer)
    {
        $data = $request->validate(['on' => ['required', 'array', 'min:1', 'max:60'], 'on.*' => ['integer']], ['on.required' => 'Письма не отмечены']);
        $rows = \App\Offers\FactReplies::all()->whereIn('letter.id', array_map('intval', $data['on']));
        $sent = 0;
        foreach ($rows as $row) {
            try {
                $answer($row['offer'], $row['letter'], $request->user(), $row['text']);
                $sent++;
            } catch (\Illuminate\Validation\ValidationException) {
                // Ответили или адреса нет — письмо остаётся задачей.
            }
        }
        $left = count(array_unique($data['on'])) - $sent;

        return back()->with($sent ? 'toast' : 'toast-danger', $sent ? 'Ответы отправляются: '.$sent.($left ? ', не отправлено: '.$left : '') : 'Ответы не отправлены: на письма уже ответили или у поставщика нет адреса');
    }

    public function pass(Request $request, Task $task, PassTask $pass)
    {
        abort_unless($task->passableBy($request->user()), 403);
        $data = $request->validate([
            'users' => ['required', 'array', 'min:1', 'max:1'],
            'users.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:2000'],
            'pin' => ['nullable', 'boolean'],
        ], ['users.required' => 'Кому передать', 'users.min' => 'Кому передать', 'users.max' => 'Ответственный один']);
        $users = array_values(array_intersect(array_map('intval', $data['users']), Owners::staffIds()));
        if (! $users) {
            return back()->withErrors(['users' => 'Кому передать']);
        }
        $pass($task, $request->user(), $users, $data['note'] ?? null, (bool) ($data['pin'] ?? false));

        return back()->with('toast', 'Передано: '.\App\Users\User::whereIn('id', $users)->get()->map->shortName()->implode(', '));
    }

    /** «Отложить…» с причиной (22.12.2026, `SnoozeTask`); `when=now` — вернуть отложенную сейчас. */
    public function snooze(Request $request, Task $task, SnoozeTask $snooze)
    {
        abort_unless($task->snoozableBy($request->user()), 403);
        if ($request->input('when') === 'now') {
            $snooze($task, $request->user(), null);

            return back()->with('toast', 'Задача возвращена');
        }
        $data = $request->validate([
            'when' => ['required', 'in:d1,d3,d7,date'],
            'until' => ['nullable', 'required_if:when,date', 'date', 'after:today', 'before:+6 months'],
            'why' => ['required', 'string', 'max:240'],
        ], ['why.required' => 'Почему откладываем', 'until.required_if' => 'До какого дня', 'until.after' => 'День уже прошёл', 'until.before' => 'Не дальше полугода']);
        $until = SnoozeTask::until($data);
        $snooze($task, $request->user(), $until, trim($data['why']));

        return back()->with('toast', 'Отложено до '.\App\Support\Ago::at($until, words: false));
    }

    public function done(Request $request, Task $task, FinishTask $finish)
    {
        abort_unless($task->finishableBy($request->user()), 403);
        $finish($task, $request->user());

        return back()->with('toast', 'Готово');
    }

    public function cancel(Request $request, Task $task, CancelTask $cancel)
    {
        abort_unless($task->cancellableBy($request->user()), 403);
        $cancel($task, $request->user());

        return back()->with('toast', 'Задача отменена');
    }
}

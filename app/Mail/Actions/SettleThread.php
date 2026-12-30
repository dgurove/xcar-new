<?php

namespace App\Mail\Actions;

use App\Mail\Candidate;
use App\Mail\Thread;
use App\Support\Nav;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * «Не про ТС» (30.12.2026, владелец: «один раз на переписку»): человек решил, что ТС за перепиской нет. Тревога (`Mail\Unhandled`)
 * молчит, пока в ней не появится номера убытка, VIN или госномера, которых сейчас нет. Кто и когда — на ветке. Цепочка «Из писем»
 * («Не заявка») решается всеми своими ветками, «Вернуть» снимает решение.
 */
final class SettleThread
{
    public function __invoke(Thread $thread, ?User $by): void
    {
        $keys = DB::table('mail_message_keys')->whereIn('message_id', $thread->messages()->select('id'))->distinct()->pluck('key')->all();
        $thread->forceFill([
            'settled_at' => now(), 'settled_by' => $by?->id,
            'settled_keys' => array_values(array_unique([...$thread->keys ?? [], ...$keys, ...$thread->settled_keys ?? []])),
        ])->saveQuietly();
        Nav::forgetStaffCounts();
    }

    public function candidate(Candidate $candidate, ?User $by, bool $restore = false): void
    {
        foreach (Thread::where('candidate_id', $candidate->id)->get() as $thread) {
            $restore ? $thread->forceFill(['settled_at' => null, 'settled_by' => null, 'settled_keys' => null])->saveQuietly() : $this($thread, $by);
        }
        Nav::forgetStaffCounts();
    }
}

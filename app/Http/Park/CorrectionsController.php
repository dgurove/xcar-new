<?php

namespace App\Http\Park;

use App\Billing\Actions\ApplyReportCorrections;
use App\Billing\Acts\ReportCorrections;
use App\Mail\Message;
use App\Mail\Scope;
use Illuminate\Http\Request;

/**
 * «Разобрать правки» у письма страховой в ветке документа месяца (04.12.2026, `ReportCorrections`): шторка с правками по
 * разделам (без денег, сумма, добавить) — фреймом при открытии; «Внести N» — `ApplyReportCorrections`.
 */
class CorrectionsController
{
    public function show(Message $message)
    {
        $fix = $this->fix($message);

        return view('park.money.corrections', ['fix' => $fix, 'message' => $message]);
    }

    public function apply(Request $request, Message $message, ApplyReportCorrections $apply)
    {
        $fix = $this->fix($message);
        $ids = array_values(array_filter((array) $request->input('ids', []), 'is_string'));
        $done = $fix ? $apply($fix, $ids, $request->user()) : 0;

        return back()->with('toast', $done ? 'Внесено правок: '.$done : 'Ничего не отмечено');
    }

    private function fix(Message $message): ?ReportCorrections
    {
        abort_unless($message->account?->scope === Scope::Park, 404);
        $message->loadMissing(['thread', 'attachments']);

        return ReportCorrections::for($message);
    }
}

<?php

namespace App\Http\Live;

use App\Http\Admin\MailController;
use App\Http\Park\MailController as ParkMailController;
use App\Http\Park\VehicleController;
use App\Mail\Account;
use App\Mail\Actions\ArchiveThread;
use App\Mail\Actions\FreezeMessages;
use App\Mail\Actions\LinkThread;
use App\Mail\Actions\SettleThread;
use App\Mail\Attachment;
use App\Mail\Candidate;
use App\Mail\CandidateState;
use App\Mail\Chains\ChainBuilder;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\SpamRescue;
use App\Mail\Thread;
use App\Mail\Unhandled;
use App\Mail\UnhandledRow;
use App\Media\PhotoIngest;
use App\Offers\OfferNumber;
use App\Park\City;
use App\Park\Vehicle;
use App\Support\Nav;
use Illuminate\Http\Request;

/**
 * Неразобранные письма владельцу (30.12.2026, `Mail\Unhandled`): список в окне поверх любого приложения и страницей `/letters`
 * (сюда ведут пуш и Telegram), «Привязать», «Не про ТС», «Отвязать». «Завести» — дверью почты на её хосте (`UnhandledRow::enroll`).
 */
final class UnhandledController
{
    /** Страница `/letters`. */
    public function page(Request $request)
    {
        self::guard($request);

        return view('live.letters');
    }

    /** Список внутри окна и страницы — фрейм. */
    public function index(Request $request)
    {
        self::guard($request);
        $items = Unhandled::items($request->user());

        return response()->view('live.unhandled', ['items' => $items, 'rows' => UnhandledRow::of(array_slice($items, 0, 20)), 'more' => max(0, count($items) - 20)])
            ->header('Cache-Control', 'no-store');
    }

    /** «Привязать»: предложение — номером или убытком, на парковке — ТС из подсказки. */
    public function link(Request $request, int $thread, LinkThread $link)
    {
        self::guard($request);

        return City::unscoped(function () use ($request, $thread, $link) {
            $thread = Thread::with('account')->findOrFail($thread);
            if ($thread->account->scope === Scope::Park) {
                $to = Vehicle::find((int) $request->input('vehicle_id'));
                $error = ['vehicle_id' => 'Нужно выбрать ТС'];
            } else {
                $to = OfferNumber::typed((string) $request->input('number'));
                $error = ['number' => 'Нет такого предложения'];
            }
            if (! $to) {
                return $this->back()->withErrors($error)->withInput(['thread' => $thread->id] + $request->only('number'));
            }
            $link($thread, $to);

            return $this->back('Привязано');
        });
    }

    /** Подсказка ТС парковки для «Привязать» — та же, что в её почте, на любом хосте. */
    public function cars(Request $request)
    {
        self::guard($request);

        return City::unscoped(fn () => app(VehicleController::class)->suggest($request));
    }

    /** «Отвязать»: письмо о другой ТС внутри чужой переписки — ветка снова ничья, и её заводят. */
    public function unlink(Request $request, int $thread, LinkThread $link)
    {
        self::guard($request);
        City::unscoped(function () use ($thread, $link) {
            $thread = Thread::with('candidate')->findOrFail($thread);
            $link->unlink($thread);
            // Цепочка той ТС уже заведена: с ней «Завести» открыло бы прежнюю.
            if ($thread->candidate?->state === CandidateState::Promoted) {
                $thread->update(['candidate_id' => null]);
            }
        });

        return $this->back('Отвязано');
    }

    /** «Не про ТС». Ждущая цепочка уходит как «Не заявка» — тем же действием, что в «Из писем». */
    public function settle(Request $request, string $kind, int $id, SettleThread $settle)
    {
        self::guard($request);
        City::unscoped(function () use ($request, $kind, $id, $settle) {
            $by = $request->user();
            if ($kind === 'spam') {
                SpamRescue::seen(Account::findOrFail($id)->id);

                return;
            }
            $candidate = $kind === 'chain' ? Candidate::findOrFail($id) : null;
            if (! $candidate) {
                $thread = $kind === 'letter' ? Thread::findOrFail($id) : Message::findOrFail($id)->thread;
                $settle($thread, $by);
                $candidate = $kind === 'letter' ? $thread->candidate : null;
            }
            if ($candidate?->state === CandidateState::New) {
                app(MailController::class)->toggleChain($candidate, false, app(ArchiveThread::class), app(FreezeMessages::class), app(ChainBuilder::class));
            }
        });

        return $this->back('Не про ТС');
    }

    /** Вложение письма: файлы и картинки читаются на любом хосте, где открыто окно. */
    public function attachment(Request $request, Attachment $attachment, PhotoIngest $photos)
    {
        self::guard($request);
        $attachment->load('message.account');
        $mail = app($attachment->message->account->scope === Scope::Park ? ParkMailController::class : MailController::class);

        return City::unscoped(fn () => $mail->attachment($request, $attachment, $photos));
    }

    private function back(?string $toast = null)
    {
        Nav::forgetStaffCounts();
        $to = redirect('/live/letters');

        return $toast ? $to->with('toast', $toast) : $to;
    }

    private static function guard(Request $request): void
    {
        abort_unless(Unhandled::sees($request->user()), 404);
    }
}

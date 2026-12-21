<?php

namespace App\Http\Controllers;

use App\Bot\Kernel\Guards;
use App\Bot\Screens\CannedReplyScreen;
use App\Bot\Screens\TicketAdminScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\MiniApp;
use App\Support\NotificationSettings;
use App\Support\PremiumEmoji;
use App\Support\TelegramSender;
use App\Support\TicketAttachments;
use App\Support\TicketDesk;
use App\Support\Ui;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

/**
 * The support desk in the mini app: the operator's queue, one ticket, a reply, a note, closing it.
 *
 * Every endpoint needs the `tickets` scope — what TicketAdminScreen asks of every one of its taps —
 * and loads the ticket with the caller's tenant id, so another shop's ticket id is a 404 here rather
 * than a leak. Replying and closing are TicketDesk::reply / TicketDesk::close: the same row in the
 * thread, the same status change, the same message (and «✏️ ادامه گفتگو» button) in the customer's
 * chat as when an admin answers in the bot.
 */
class MiniAppStaffTicketsController extends MiniAppStaffController
{
    /** The queue: the bot's filter tabs, 20 a page, with how long each customer has waited. */
    public function staffTickets(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;

        $filter = self::text($request, 'filter');
        $filter = isset(TicketAdminScreen::FILTERS[$filter]) ? $filter : 'all';
        $me = (int) $user->telegram_id;
        $slaHours = NotificationSettings::forTenant($tenant)['ticket_sla_hours'];

        $page = self::pageOf($request);
        // One customer's tickets, every status (the «تیکت‌ها» row of a customer file); otherwise the queue.
        $customer = self::scalar($request, 'customer');
        $base = $customer !== null
            ? Ticket::where('tenant_id', $tenant->id)->where('bot_user_id', (int) $customer)
            : TicketAdminScreen::queue($tenant, $filter, $me);
        $total = (clone $base)->count();
        $rows = $base->with('botUser')
            ->when($filter === 'old', fn ($q) => $q->oldest('last_message_at'), fn ($q) => $q->latest('last_message_at'))
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        return response()->json([
            'ok' => true,
            'filter' => $filter,
            'filters' => collect(TicketAdminScreen::FILTERS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
            'slaHours' => $slaHours,
            'tickets' => $rows->map(fn (Ticket $t) => $this->queueRow($t, $me, $slaHours))->values(),
            'page' => $page,
            'total' => $total,
            'more' => ($page + 1) * self::PER_PAGE < $total,
        ]);
    }

    /** @return array<string, mixed> */
    private function queueRow(Ticket $t, int $me, int $slaHours): array
    {
        // Waiting is the bot's own reading: `open` means the customer wrote last, and last_message_at is
        // when their wait began (TicketAdminScreen::waitingSince).
        $since = TicketAdminScreen::waitingSince($t);
        $hours = $since ? (int) $since->diffInHours(now()) : 0;
        $owner = (int) ($t->assigned_to ?? 0);

        return [
            'id' => $t->id,
            'subject' => PremiumEmoji::strip(Ui::clip((string) $t->subject, 120)),
            'status' => $t->status,
            'waiting' => $since !== null,
            'waitingHours' => $hours,
            // Nobody is reminded about an archived ticket, so its card does not cry late either.
            'late' => $since !== null && $hours >= $slaHours && $t->archived_at === null,
            'archived' => $t->archived_at !== null,
            'assigned' => $owner === 0 ? null : ($owner === $me ? 'me' : 'other'),
            'customer' => self::personOf($t->botUser),
            'last' => self::whenOf($t->last_message_at),
        ];
    }

    private function ticketOf(Tenant $tenant, Request $request, array $with = []): ?Ticket
    {
        return Ticket::where('tenant_id', $tenant->id)->with($with)->find(self::scalar($request, 'id'));
    }

    private static function notFound(): JsonResponse
    {
        return response()->json(['error' => 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.'], 404);
    }

    /** One ticket: its customer, the service it is about, and the whole thread including internal notes. */
    public function staffTicket(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;

        $ticket = $this->ticketOf($tenant, $request, ['botUser', 'account.panel']);
        if (! $ticket) {
            return self::notFound();
        }
        // Opening it is reading it, as in the bot: the customer's double tick on the operator's side.
        $ticket->markReadBy('admin');

        $account = $ticket->account;
        // «👤 پروندهٔ مشتری در ربات» — only for staff the bot would show the card to (the `users` scope, as
        // an owner); anyone else simply has no button rather than one that leads to a refusal.
        $canOpenCard = $ticket->botUser && app(Guards::class)->owner($tenant, (int) $user->telegram_id, 'users')->allowed;

        return response()->json([
            'ok' => true,
            'reactions' => self::REACTIONS,
            'customerCard' => $canOpenCard ? MiniApp::ADMIN_USER_START.$ticket->botUser->id : null,
            'ticket' => $this->detail($ticket, (int) $user->telegram_id) + [
                'service' => $account ? [
                    'label' => PremiumEmoji::strip($account->displayName()),
                    'status' => $account->status,
                    'panel' => $account->panel?->name,
                    'expires' => self::whenOf($account->expires_at),
                ] : null,
                'messages' => $ticket->messages()->get()->map(fn (TicketMessage $m) => $this->messageView($tenant, $user, $m))->values(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function detail(Ticket $ticket, int $me): array
    {
        $owner = (int) ($ticket->assigned_to ?? 0);

        return [
            'id' => $ticket->id,
            'subject' => PremiumEmoji::strip((string) $ticket->subject),
            'status' => $ticket->status,
            'customer' => self::personOf($ticket->botUser),
            'assigned' => $owner === 0 ? null : ($owner === $me ? 'me' : 'other'),
            'last' => self::whenOf($ticket->last_message_at),
            'archived' => $ticket->archived_at !== null,
        ];
    }

    /** @return array<string, mixed> */
    private function messageView(Tenant $tenant, BotUser $staff, TicketMessage $m): array
    {
        return [
            'id' => $m->id,
            'sender' => $m->sender,
            // The staff's own note: part of THIS thread and never of the customer's.
            'internal' => (bool) $m->is_internal,
            'author' => $m->sender === 'admin' && $m->author_id ? TicketAdminScreen::adminName($tenant, (int) $m->author_id) : null,
            'body' => $m->body,
            'read' => (bool) $m->read_at,
            'edited' => $m->edited_at !== null,
            'reaction' => $m->reaction,
            'staffReaction' => $m->staff_reaction,
            'when' => self::whenOf($m->created_at),
            'att' => TicketAttachments::staffPayload($tenant, $staff, $m),
        ];
    }

    public function staffTicketReact(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;
        $emoji = $request->input('emoji') ?? ($request->exists('emoji') ? '' : null);
        if (! is_string($emoji) || ($emoji !== '' && ! in_array($emoji, self::REACTIONS, true))) {
            return response()->json(['error' => 'این واکنش پشتیبانی نمی‌شود.'], 422);
        }
        $ticket = $this->ticketOf($tenant, $request);
        $message = $ticket?->messages()->forCustomer()->find(self::scalar($request, 'message'));
        if (! $message) {
            return self::notFound();
        }
        $message->update(['staff_reaction' => $emoji !== '' ? $emoji : null]);

        return response()->json(['ok' => true, 'staffReaction' => $message->staff_reaction]);
    }

    /**
     * An attachment of any ticket of THIS shop, streamed through us.
     *
     * Same proxy and same safe-type table as the customer's ticketFile(), bound to the admin instead
     * of the customer: the scope is re-asked on every request and the message is looked up through
     * the ticket's tenant, never through the customer.
     */
    public function staffTicketFile(Request $request, string $slug, string $message): Response|JsonResponse
    {
        $auth = $this->staffFile($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        $row = TicketMessage::whereKey((int) $message)
            ->whereHas('ticket', fn ($q) => $q->where('tenant_id', $tenant->id))
            ->first();
        if (! $row || ! $row->hasAttachment()) {
            return response()->json(['error' => 'فایل یافت نشد.'], 404);
        }
        $blob = TicketAttachments::read($tenant, $row);
        if (! $blob) {
            return response()->json(['error' => 'دریافت فایل ممکن نشد.'], 502);
        }
        [$bytes, $mime] = $blob;

        $safe = [
            'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf',
            'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/wav', 'video/mp4',
        ];
        $type = in_array(strtolower($mime), $safe, true) ? strtolower($mime) : 'application/octet-stream';
        $inline = str_starts_with($type, 'image/') || str_starts_with($type, 'audio/') || str_starts_with($type, 'video/');

        return response($bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode((string) ($row->attachment_name ?: 'file')),
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Answer the customer — text, a file, or both — exactly as an admin's reply in the bot.
     *
     * TicketDesk::reply records the message, moves the ticket to `pending`, and delivers it to the
     * customer's chat with the «✏️ ادامه گفتگو» button, keeping the Telegram message id so a later
     * correction follows it. A reply that was recorded but could not be delivered still answers
     * ok — it is in the thread — with `delivered: false` and the reason, as the bot's confirmation does.
     *
     * An optional client `key` makes a retried request (a dropped response, a double tap on a slow
     * network) post once: the second attempt is refused with 409 and the thread is untouched.
     */
    public function staffTicketReply(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;

        $ticket = $this->ticketOf($tenant, $request, ['botUser']);
        if (! $ticket) {
            return self::notFound();
        }
        $body = mb_substr(trim(self::text($request, 'body')), 0, 2000);
        $file = $request->file('file');
        // `file[]=…` arrives as a list, not a file — refused like any other broken upload.
        if ($request->hasFile('file') || $request->exists('file')) {
            if ($reason = TicketAttachments::refusal($file instanceof UploadedFile ? $file : null)) {
                return response()->json(['error' => $reason], 422);
            }
        }
        if ($body === '' && ! $file) {
            return response()->json(['error' => 'متن پیام خالی است.'], 422);
        }

        $key = self::keyOf($request);
        if ($key !== null && ! $this->firstUse($tenant, $user, 'staffreply', $key)) {
            return response()->json(['error' => 'این پاسخ قبلاً ارسال شده است.', 'code' => 'duplicate'], 409);
        }

        $lock = Cache::lock('miniapp:staffreply:'.$ticket->id, 15);
        if (! $lock->get()) {
            return self::busy();
        }

        try {
            $bot = TelegramSender::bot($tenant);
            if ($bot === null) {
                return response()->json(['error' => 'ربات این فروشگاه در دسترس نیست.', 'code' => 'bot'], 503);
            }
            $attachment = $file instanceof UploadedFile ? TicketAttachments::fromStaffUpload($tenant, $file) : [];
            [$message, $failure] = TicketDesk::reply($bot, $ticket, $body, $attachment, (int) $user->telegram_id);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'delivered' => $failure === null,
            'warning' => $failure,
            'message' => $this->messageView($tenant, $user, $message->fresh() ?? $message),
            'status' => $ticket->fresh()?->status,
        ]);
    }

    /** An internal note: recorded in the thread, shown to staff, never sent to the customer. */
    public function staffTicketNote(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;

        $ticket = $this->ticketOf($tenant, $request);
        if (! $ticket) {
            return self::notFound();
        }
        $text = trim(self::text($request, 'body'));
        if ($text === '') {
            return response()->json(['error' => 'یادداشت خالی است.'], 422);
        }
        $key = self::keyOf($request);
        if ($key !== null && ! $this->firstUse($tenant, $user, 'staffnote', $key)) {
            return response()->json(['error' => 'این یادداشت قبلاً ثبت شده است.', 'code' => 'duplicate'], 409);
        }

        $note = $ticket->note((int) $user->telegram_id, $text);

        return response()->json(['ok' => true, 'message' => $this->messageView($tenant, $user, $note)]);
    }

    /** Close the ticket and tell the customer — once: closing a closed ticket changes nothing and says nothing. */
    public function staffTicketClose(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        $ticket = $this->ticketOf($tenant, $request, ['botUser']);
        if (! $ticket) {
            return self::notFound();
        }

        $lock = Cache::lock('miniapp:staffclose:'.$ticket->id, 15);
        if (! $lock->get()) {
            return self::busy();
        }

        try {
            if ($ticket->fresh()?->status === 'closed') {
                return response()->json(['ok' => true, 'already' => true, 'status' => 'closed']);
            }
            if ($bot = TelegramSender::bot($tenant)) {
                TicketDesk::close($bot, $ticket);
            } else {
                $ticket->update(['status' => 'closed']);
            }
        } finally {
            $lock->release();
        }

        return response()->json(['ok' => true, 'already' => false, 'status' => 'closed']);
    }

    /** «🗄 آرشیو» — off the queue, or back on it. The customer is not told (Ticket::archive). */
    public function staffTicketArchive(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        $ticket = $this->ticketOf($tenant, $request);
        if (! $ticket) {
            return self::notFound();
        }
        $ticket->archive($request->boolean('archived', true));

        return response()->json(['ok' => true, 'archived' => $ticket->archived_at !== null]);
    }

    /** The shop's saved replies (the bot's «📋 پاسخ آماده»), to put into the reply box. */
    public function staffCanned(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'tickets');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        return response()->json(['ok' => true, 'replies' => collect(CannedReplyScreen::all($tenant))
            ->map(fn (array $r, int $i) => ['index' => $i, 'title' => $r['title'], 'body' => $r['body']])->values()]);
    }
}

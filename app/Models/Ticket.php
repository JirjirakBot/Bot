<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Ticket extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'last_message_at' => 'datetime',
        'meta' => 'array',
        'rating' => 'integer',
        'rated_at' => 'datetime',
        'survey_asked_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }

    /** The service this ticket is about, when it is about one (disruption reports always are). */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class)->orderBy('id');
    }

    /**
     * Post a message to this ticket and bump its activity/status.
     *
     * @param  array<string, mixed>  $attachment  the `attachment_*` columns, when the message carries a
     *                                            photo or file (see TicketAttachments). The body may then be empty.
     */
    public function post(string $sender, string $body, array $attachment = [], ?int $authorId = null): TicketMessage
    {
        $msg = $this->messages()->create(array_merge([
            'sender' => $sender,
            'body' => mb_substr(trim($body), 0, 2000),
            // Which admin wrote it (their Telegram id), so a reply and a note can say whose they are.
            'author_id' => $sender === 'admin' ? $authorId : null,
        ], array_intersect_key($attachment, array_flip(TicketMessage::ATTACHMENT_COLUMNS))));
        // A reply from either side re-opens a closed ticket and refreshes its activity time.
        //
        // A CUSTOMER writing starts a new wait, and so a new SLA: the «تیکت بی‌پاسخ» alert is stamped
        // once per wait, not once per ticket. Left in place, the stamp meant a customer who wrote
        // again after an answer could wait for days with nobody ever alerted.
        $changes = [
            'status' => $sender === 'admin' ? 'pending' : 'open',
            'last_message_at' => now(),
        ];
        $meta = $this->meta ?? [];
        if ($sender !== 'admin' && array_key_exists('sla_alerted_at', $meta)) {
            unset($meta['sla_alerted_at']);
            $changes['meta'] = $meta;
        }
        $this->update($changes);

        return $msg;
    }

    /**
     * Leave a note for the other admins — never shown or sent to the customer.
     *
     * Deliberately NOT post(): a note is not an answer. It must not flip the ticket to «پاسخ داده شد»
     * (which would take it off «⏰ منتظرترین» while the customer is still waiting), nor move
     * `last_message_at`, which is when the customer started waiting.
     */
    public function note(int $authorId, string $body): TicketMessage
    {
        return $this->messages()->create([
            'sender' => 'admin',
            'is_internal' => true,
            'author_id' => $authorId,
            'body' => mb_substr(trim($body), 0, 2000),
        ]);
    }

    /**
     * How long «پشتیبانی در حال نوشتن…» shows after an admin opens the reply box.
     *
     * The bot never sees an admin type — Telegram does not tell bots — so this is the nearest honest
     * signal: somebody tapped «✍️ پاسخ» on this ticket a moment ago. A cache key with a short life,
     * cleared when the reply lands; an abandoned reply simply ages out.
     */
    public const TYPING_SECONDS = 90;

    public function staffStartedTyping(): void
    {
        Cache::put("ticket-typing:{$this->id}", true, self::TYPING_SECONDS);
    }

    public function staffStoppedTyping(): void
    {
        Cache::forget("ticket-typing:{$this->id}");
    }

    public function staffIsTyping(): bool
    {
        return Cache::has("ticket-typing:{$this->id}");
    }

    /** Mark the OTHER party's messages as read (drives the double-tick). */
    public function markReadBy(string $reader): void
    {
        $this->messages()->forCustomer()->where('sender', $reader === 'user' ? 'admin' : 'user')
            ->whereNull('read_at')->update(['read_at' => now()]);
    }
}

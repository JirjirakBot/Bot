<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketMessage extends Model
{
    protected $guarded = [];

    /** The columns an attachment is made of — what Ticket::post() accepts beside the body. */
    public const ATTACHMENT_COLUMNS = [
        'attachment_type', 'attachment_file_id', 'attachment_path',
        'attachment_name', 'attachment_mime', 'attachment_size',
    ];

    protected $casts = [
        'read_at' => 'datetime',
        'attachment_size' => 'integer',
        'is_internal' => 'boolean',
        'author_id' => 'integer',
        'edited_at' => 'datetime',
        'peer_read_at' => 'datetime',
        'delivered_message_id' => 'integer',
    ];

    /**
     * Only what the customer may see: everything except the staff's internal notes.
     *
     * EVERY customer-facing read goes through this — the mini-app thread, its polling, its unread
     * badge, the bot's own thread, a reaction lookup, the attachment proxy. A note is `sender =
     * admin`, so a query that forgets this scope shows the customer what the staff wrote about them.
     */
    public function scopeForCustomer(Builder $query): Builder
    {
        return $query->where('is_internal', false);
    }

    /** How long the customer has to correct a message. */
    public const CUSTOMER_EDIT_HOURS = 48;

    /**
     * May the customer still correct this message?
     *
     * Their own, recent, on a ticket that is still open — and not yet ANSWERED. Once support has
     * replied after it, the question is on the record the answer was written against; rewriting it
     * then makes the reply look wrong and the support person look careless. Anything to add after
     * that is a new message.
     *
     * @param  int  $lastReplyId  the newest customer-visible admin message on the ticket (0 = none)
     */
    public function customerMayEdit(Ticket $ticket, int $lastReplyId): bool
    {
        return $this->sender === 'user'
            && ! $this->is_internal
            && $ticket->status !== 'closed'
            && $this->id > $lastReplyId
            && $this->created_at !== null
            && $this->created_at->gt(now()->subHours(self::CUSTOMER_EDIT_HOURS));
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** Does this message carry a photo or a file? */
    public function hasAttachment(): bool
    {
        return $this->attachment_type !== null
            && ($this->attachment_file_id !== null || $this->attachment_path !== null);
    }

    /** Can this attachment be shown inline as a picture (rather than offered as a download)? */
    public function isImage(): bool
    {
        return $this->hasAttachment()
            && ($this->attachment_type === 'photo' || str_starts_with((string) $this->attachment_mime, 'image/'));
    }

    /**
     * Can a browser play this in place — «audio» or «video» — or null.
     *
     * Read from the kind the bot recorded and, for a document, its declared type: a voice memo sent
     * as a file is still something to listen to.
     */
    public function playableAs(): ?string
    {
        if (! $this->hasAttachment()) {
            return null;
        }

        return match (true) {
            in_array($this->attachment_type, ['voice', 'audio'], true) => 'audio',
            in_array($this->attachment_type, ['video', 'video_note'], true) => 'video',
            str_starts_with((string) $this->attachment_mime, 'audio/') => 'audio',
            str_starts_with((string) $this->attachment_mime, 'video/') => 'video',
            default => null,
        };
    }

    /** «📷 عکس» / «🎤 پیام صوتی» / «📄 invoice.pdf» — the one line a Telegram thread can show for an attachment. */
    public function attachmentLabel(): string
    {
        if (! $this->hasAttachment()) {
            return '';
        }

        return match (true) {
            $this->attachment_type === 'photo' => '📷 عکس',
            $this->attachment_type === 'voice' => '🎤 پیام صوتی',
            $this->attachment_type === 'video_note' => '📹 ویدیو مسیج',
            $this->attachment_type === 'video' => '🎬 ویدیو',
            $this->attachment_type === 'audio' => '🎵 '.($this->attachment_name ?: 'فایل صوتی'),
            default => '📄 '.($this->attachment_name ?: 'فایل'),
        };
    }
}

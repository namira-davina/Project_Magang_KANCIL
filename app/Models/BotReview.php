<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bot rating/review prompt and the applicant's answer.
 *
 * Status: Menunggu (asked, waiting for 1-5) -> Dinilai (rated, waiting for optional comment) -> Selesai;
 *         Menunggu -> Dilewati (applicant typed 0) / Diabaikan (other message, or no answer before expires_at).
 */
class BotReview extends Model
{
    public const WAITING = 'Menunggu';

    public const RATED = 'Dinilai';

    public const DONE = 'Selesai';

    public const SKIPPED = 'Dilewati';

    public const IGNORED = 'Diabaikan';

    public const PENDING = [self::WAITING, self::RATED];

    public const STATUSES = [self::WAITING, self::RATED, self::DONE, self::SKIPPED, self::IGNORED];

    public const TRIGGER_TICKET = 'ticket';

    public const TRIGGER_SESSION = 'session';

    public const TRIGGER_LABELS = [
        self::TRIGGER_TICKET => 'Tiket selesai',
        self::TRIGGER_SESSION => 'Sesi bot berakhir',
    ];

    protected $fillable = [
        'conversation_id',
        'whatsapp_number',
        'service_ticket_id',
        'trigger',
        'status',
        'rating',
        'comment',
        'session_no',
        'prompted_at',
        'expires_at',
        'rated_at',
        'completed_at',
    ];

    protected $casts = [
        'rating' => 'integer',
        'session_no' => 'integer',
        'prompted_at' => 'datetime',
        'expires_at' => 'datetime',
        'rated_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(ServiceTicket::class, 'service_ticket_id');
    }

    /** Prompt still waiting for a rating or comment, and not expired. */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereIn('status', self::PENDING)->where('expires_at', '>', now());
    }

    /** Applicant gave a rating (with or without a comment). */
    public function scopeRated(Builder $query): Builder
    {
        return $query->whereNotNull('rating');
    }

    public function isPending(): bool
    {
        return in_array($this->status, self::PENDING, true) && $this->expires_at->isFuture();
    }
}

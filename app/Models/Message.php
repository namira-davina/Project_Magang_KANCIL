<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    // Table has created_at only (see kancil_sapa.sql).
    public const UPDATED_AT = null;

    protected $table = 'messages';

    protected $fillable = [
        'conversation_id',
        'sender_type',
        'sender_user_id',
        'message_type',
        'message_text',
        'attachment_path',
        'attachment_mime',
        'attachment_size',
        'attachment_name',
        'faq_id',
        'is_read',
        'sent_at',
        'external_message_id',
        'client_uuid',
        'delivery_status',
        'delivery_error',
        'meta',
        'raw_payload',
    ];

    protected $casts = [
        'is_read' => 'boolean',
        'sent_at' => 'datetime',
        'attachment_size' => 'integer',
        'meta' => 'array',
        'raw_payload' => 'array',
    ];

    /**
     * Isi kolom lampiran dari hasil WhatsappMessenger::storeMedia(); bila gagal, alasan dicatat di meta.media_error.
     *
     * @param  array{attachment_path: ?string, attachment_mime: ?string, attachment_size: ?int, attachment_name: ?string, error: ?string}  $stored
     */
    public function applyStoredMedia(array $stored): void
    {
        $error = $stored['error'] ?? null;
        unset($stored['error']);

        $meta = $this->meta ?? [];
        unset($meta['media_error']);

        if ($error !== null) {
            $meta['media_error'] = $error;
        }

        $this->update($stored + ['meta' => $meta ?: null]);
    }

    /** Jenis tampilan lampiran di dashboard: image | pdf | audio | video | file. */
    public function attachmentKind(): string
    {
        $mime = strtolower((string) ($this->attachment_mime ?? $this->meta['media_mime'] ?? ''));

        return match (true) {
            $this->message_type === 'image' && ! str_contains($mime, 'svg') => 'image',
            str_starts_with($mime, 'application/pdf') => 'pdf',
            $this->message_type === 'audio' || str_starts_with($mime, 'audio/') => 'audio',
            str_starts_with($mime, 'video/') => 'video',
            default => 'file',
        };
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function faq(): BelongsTo
    {
        return $this->belongsTo(Faq::class, 'faq_id');
    }
}

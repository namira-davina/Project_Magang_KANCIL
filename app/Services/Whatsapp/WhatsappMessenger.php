<?php

namespace App\Services\Whatsapp;

use App\Jobs\SendWhatsappMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\BalesOtomatis\WebhookData;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Menyimpan pesan keluar lalu mengantrekan pengiriman ke WhatsApp,
 * serta mencari/membuat percakapan dari data webhook dan menyimpan lampiran.
 */
class WhatsappMessenger
{
    public const MEDIA_DISK = 'media';

    public const MAX_MEDIA_BYTES = 10 * 1024 * 1024;

    /** Lampiran dari pemohon dan dari HP kantor. */
    public const INBOX_PREFIX = 'wa-media';

    /** Lampiran yang dikirim petugas dari dashboard (satu-satunya yang boleh diambil gateway). */
    public const OUTBOX_PREFIX = 'wa-outbox';

    /** Hasil finfo yang tidak meyakinkan: pakai MIME kiriman gateway. */
    private const INCONCLUSIVE_MIMES = ['application/octet-stream', 'text/plain', 'application/x-empty', 'inode/x-empty'];

    /**
     * @param  array{message_type?: string, attachment_path?: string, attachment_mime?: ?string, attachment_size?: ?int, attachment_name?: ?string}  $attachment
     */
    public function queue(
        Conversation $conversation,
        ?string $text,
        string $senderType = 'bot',
        ?int $userId = null,
        ?int $faqId = null,
        array $meta = [],
        array $attachment = [],
    ): Message {
        $isWhatsapp = $conversation->channel === 'whatsapp';

        $message = $conversation->messages()->create([
            'sender_type' => $senderType,
            'sender_user_id' => $userId,
            'message_type' => $attachment['message_type'] ?? 'text',
            'message_text' => $text,
            'attachment_path' => $attachment['attachment_path'] ?? null,
            'attachment_mime' => $attachment['attachment_mime'] ?? null,
            'attachment_size' => $attachment['attachment_size'] ?? null,
            'attachment_name' => $attachment['attachment_name'] ?? null,
            'faq_id' => $faqId,
            'is_read' => true,
            'sent_at' => now(),
            'client_uuid' => (string) Str::uuid(),
            'delivery_status' => $isWhatsapp ? 'queued' : null,
            'meta' => $meta ?: null,
        ]);

        $conversation->forceFill(['last_message_at' => now()])->save();

        if ($isWhatsapp) {
            $this->send($message, $senderType);
        }

        return $message;
    }

    /**
     * Petugas mengirim gambar/dokumen dari dashboard. $mime = hasil validasi isi berkas (bukan ekstensi).
     *
     * @throws Throwable bila berkas gagal disimpan
     */
    public function queueAttachment(Conversation $conversation, UploadedFile $file, string $mime, ?string $caption, int $userId): Message
    {
        $binary = (string) file_get_contents($file->getRealPath());
        $stored = $this->putMedia($conversation, $binary, $mime, $file->getClientOriginalName(), self::OUTBOX_PREFIX, nameFirst: false);
        $caption = $caption !== null && trim($caption) !== '' ? trim($caption) : null;

        return $this->queue($conversation, $caption, 'petugas', $userId, attachment: [
            'message_type' => str_starts_with($stored['attachment_mime'], 'image/') ? 'image' : 'document',
            ...$stored,
        ]);
    }

    /** Balasan bot/AI langsung dikirim (tanpa antre) bila kancil.reply_inline; kegagalan jatuh ke antrean. */
    private function send(Message $message, string $senderType): void
    {
        if (! config('kancil.reply_inline') || ! in_array($senderType, ['bot', 'ai'], true)) {
            SendWhatsappMessage::dispatch($message->id);

            return;
        }

        try {
            SendWhatsappMessage::dispatchSync($message->id);
        } catch (Throwable $e) {
            report($e);
            SendWhatsappMessage::dispatch($message->id);
        }
    }

    /** Percakapan yang sudah ada untuk kontak ini (tanpa membuat baru). */
    public function findConversation(WebhookData $data): ?Conversation
    {
        $chatId = $data->chatId();
        $phone = $data->phone();

        $conversation = $chatId ? Conversation::where('wa_chat_id', $chatId)->first() : null;

        // Satu kontak bisa datang dengan chat_id berbeda (pesan masuk @lid, echo keluar @s.whatsapp.net).
        // Cocokkan lewat nomor agar tidak terbentuk percakapan ganda.
        if (! $conversation && $phone) {
            $conversation = Conversation::where('whatsapp_number', $phone)->oldest('id')->first();
        }

        return $conversation;
    }

    public function resolveConversation(WebhookData $data, ?string $deviceKey = null): Conversation
    {
        $chatId = $data->chatId();
        $phone = $data->phone();

        $conversation = $this->findConversation($data);

        $conversation ??= new Conversation([
            'channel' => 'whatsapp',
            'conversation_mode' => Conversation::MODE_BOT,
            'started_at' => now(),
        ]);

        $conversation->fill(array_filter([
            'wa_chat_id' => $conversation->wa_chat_id ?: $chatId,
            'whatsapp_number' => $conversation->whatsapp_number ?: $phone,
            'device_key' => $deviceKey ?: $conversation->device_key,
            'channel' => 'whatsapp',
        ], fn ($v) => $v !== null));

        $conversation->save();

        return $conversation;
    }

    /**
     * Simpan media base64 (WA non-resmi) ke disk privat. Tidak pernah melempar exception:
     * pesan pemohon tetap tercatat walau lampirannya gagal disimpan.
     *
     * @return array{attachment_path: ?string, attachment_mime: ?string, attachment_size: ?int, attachment_name: ?string, error: ?string}
     */
    public function storeMedia(Conversation $conversation, WebhookData $data, string $prefix = self::INBOX_PREFIX): array
    {
        $result = [
            'attachment_path' => null,
            'attachment_mime' => self::normalizeMime($data->mediaMime()),
            'attachment_size' => null,
            'attachment_name' => self::safeName($data->mediaName()),
            'error' => null,
        ];

        $body = $data->mediaBody();

        if (! $body) {
            return ['error' => 'kosong'] + $result;
        }

        if (strlen($body) > (int) ceil(self::MAX_MEDIA_BYTES * 4 / 3) + 4) {
            return ['error' => 'terlalu_besar'] + $result;
        }

        if (str_contains($body, ',') && str_starts_with($body, 'data:')) {
            $body = substr($body, strpos($body, ',') + 1);
        }

        $binary = base64_decode($body, true);

        if ($binary === false || $binary === '') {
            Log::warning('Media WhatsApp tidak bisa didekode.', ['conversation_id' => $conversation->id]);

            return ['error' => 'base64_rusak'] + $result;
        }

        if (strlen($binary) > self::MAX_MEDIA_BYTES) {
            return ['error' => 'terlalu_besar'] + $result;
        }

        try {
            return ['error' => null] + $this->putMedia($conversation, $binary, $data->mediaMime(), $data->mediaName(), $prefix);
        } catch (Throwable $e) {
            Log::error('Gagal menyimpan media WhatsApp.', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);

            return ['error' => 'gagal_tulis'] + $result;
        }
    }

    /**
     * Tulis berkas ke disk media dan pastikan ukurannya sesuai.
     *
     * @return array{attachment_path: string, attachment_mime: string, attachment_size: int, attachment_name: ?string}
     *
     * @throws Throwable
     */
    public function putMedia(Conversation $conversation, string $binary, ?string $declaredMime, ?string $name, string $prefix, bool $nameFirst = true): array
    {
        $mime = self::detectMime($binary, $declaredMime);
        $extension = $nameFirst ? self::extensionFor($declaredMime ?: $mime, $name) : self::extensionFor($mime, null);
        $path = "{$prefix}/{$conversation->id}/".Str::uuid().($extension ? ".{$extension}" : '');
        $disk = Storage::disk(self::MEDIA_DISK);

        $disk->put($path, $binary);

        if ($disk->size($path) !== strlen($binary)) {
            $disk->delete($path);

            throw new RuntimeException("Ukuran berkas tersimpan tidak sesuai: {$path}");
        }

        return [
            'attachment_path' => $path,
            'attachment_mime' => $mime,
            'attachment_size' => strlen($binary),
            'attachment_name' => self::safeName($name),
        ];
    }

    /** MIME dari isi berkas; bila tidak meyakinkan, MIME kiriman (dinormalisasi). */
    public static function detectMime(string $binary, ?string $declared = null): string
    {
        $detected = (new finfo(FILEINFO_MIME_TYPE))->buffer($binary) ?: 'application/octet-stream';

        if (in_array($detected, self::INCONCLUSIVE_MIMES, true) && ($normalized = self::normalizeMime($declared))) {
            return $normalized;
        }

        return $detected;
    }

    public static function normalizeMime(?string $mime): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));

        return preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime) ? mb_substr($mime, 0, 100) : null;
    }

    /** Nama berkas aman untuk header dan tampilan (bukan untuk path). */
    public static function safeName(?string $name): ?string
    {
        $name = basename(str_replace('\\', '/', (string) $name));
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '', $name) ?? '';
        $name = trim($name, " .\t");

        return $name === '' ? null : mb_substr($name, 0, 120);
    }

    public static function extensionFor(?string $mime, ?string $name): ?string
    {
        $fromName = $name ? strtolower(pathinfo($name, PATHINFO_EXTENSION)) : '';

        if ($fromName !== '' && preg_match('/^[a-z0-9]{1,8}$/', $fromName)) {
            return $fromName;
        }

        return match (strtolower(explode(';', (string) $mime)[0])) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'application/pdf' => 'pdf',
            'audio/ogg' => 'ogg',
            'audio/opus' => 'opus',
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            'video/mp4' => 'mp4',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.ms-excel' => 'xls',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            default => null,
        };
    }
}

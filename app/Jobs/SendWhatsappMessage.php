<?php

namespace App\Jobs;

use App\Models\Message;
use App\Services\BalesOtomatis\BalesOtomatisClient;
use App\Services\BalesOtomatis\BalesOtomatisException;
use App\Services\Whatsapp\OutgoingAttachment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Kirim satu pesan keluar (bot/AI/petugas) lewat BalesOtomatis dan perbarui delivery_status.
 */
class SendWhatsappMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public readonly int $messageId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 90];
    }

    public function handle(BalesOtomatisClient $client): void
    {
        $message = Message::with('conversation')->find($this->messageId);

        if (! $message || in_array($message->delivery_status, ['sent', 'delivered', 'read'], true)) {
            return;
        }

        $phone = $message->conversation?->recipientPhone();

        if (! $phone) {
            $this->fail($message, 'Nomor WhatsApp kontak tidak diketahui (kontak LID tanpa nomor).');

            return;
        }

        if (! $client->isConfigured()) {
            $this->fail($message, 'BalesOtomatis belum dikonfigurasi (API key / number_id kosong).');

            return;
        }

        if (! $client->isWaba() && ! app()->runningUnitTests()) {
            $delayMs = (int) config('balesotomatis.reply_delay_ms', 0);
            if ($delayMs > 0) {
                usleep(($delayMs + random_int(0, 600)) * 1000);
            }
        }

        if ($message->attachment_path && $client->isWaba()) {
            $this->fail($message, 'Kirim lampiran belum didukung untuk kanal WhatsApp resmi (WABA).');

            return;
        }

        try {
            $externalId = $message->attachment_path
                ? $this->sendMedia($client, $phone, $message)
                : $client->sendText($phone, (string) $message->message_text, $message->client_uuid);
        } catch (BalesOtomatisException $e) {
            $sync = $this->job === null || $this->job instanceof SyncJob;

            if ($e->retryable && $this->attempts() < $this->tries) {
                $message->update(['delivery_error' => $e->getMessage()]);
                $delay = $this->backoff()[$this->attempts() - 1] ?? 90;

                if (! $sync) {
                    $this->release($delay);
                } elseif (config('queue.default') !== 'sync') {
                    // Dikirim langsung (tanpa worker): ulangi lewat antrean agar tidak hilang.
                    static::dispatch($this->messageId)->delay($delay);
                }

                return;
            }

            $this->fail($message, $e->getMessage());

            return;
        }

        $message->update([
            'delivery_status' => 'sent',
            'delivery_error' => null,
            'external_message_id' => $externalId && ! Message::where('external_message_id', $externalId)->exists()
                ? $externalId
                : $message->external_message_id,
        ]);
    }

    /**
     * Gambar → foto (image_url), lainnya → berkas (file_url). URL bertanda tangan dibuat ulang tiap percobaan.
     *
     * @throws BalesOtomatisException
     */
    private function sendMedia(BalesOtomatisClient $client, string $phone, Message $message): ?string
    {
        $name = $message->attachment_name ?: basename((string) $message->attachment_path);
        $extension = strtolower(pathinfo((string) $message->attachment_path, PATHINFO_EXTENSION));

        // Nama asli dipertahankan apa adanya (huruf besar, spasi, ekstensi asli); route meng-encode-nya di URL.
        if ($extension !== '' && pathinfo($name, PATHINFO_EXTENSION) === '') {
            $name .= ".{$extension}";
        }

        $url = URL::temporarySignedRoute(
            'media.gateway',
            now()->addMinutes((int) config('kancil.media_gateway_ttl_minutes', 30)),
            ['message' => $message->id, 'nama' => $name],
        );

        $caption = $message->message_text !== null && $message->message_text !== '' ? $message->message_text : null;

        return in_array($message->attachment_mime, OutgoingAttachment::PHOTO_MIMES, true)
            ? $client->sendImage($phone, $url, $caption, $message->client_uuid)
            : $client->sendFile($phone, $url, $caption, $message->client_uuid);
    }

    public function failed(?Throwable $exception): void
    {
        Message::whereKey($this->messageId)->update([
            'delivery_status' => 'failed',
            'delivery_error' => mb_substr((string) $exception?->getMessage(), 0, 1000),
        ]);
    }

    private function fail(Message $message, string $reason): void
    {
        $message->update(['delivery_status' => 'failed', 'delivery_error' => $reason]);
    }
}

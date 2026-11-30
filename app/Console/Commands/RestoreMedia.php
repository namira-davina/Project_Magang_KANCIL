<?php

namespace App\Console\Commands;

use App\Models\Message;
use App\Models\WebhookEvent;
use App\Services\BalesOtomatis\WebhookData;
use App\Services\Whatsapp\WhatsappMessenger;
use finfo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Pulihkan lampiran pesan yang berkasnya belum ada (mis. foto dari HP kantor sebelum fitur ini)
 * dari webhook_events (retensi 30 hari), dan isi ukuran/MIME lampiran lama.
 * Default dry-run. Di prod jalankan sebagai pemilik berkas: sudo -u www-data php artisan kancil:media-pulihkan
 */
class RestoreMedia extends Command
{
    protected $signature = 'kancil:media-pulihkan
        {--apply : Benar-benar menulis berkas dan memperbarui database (default: hanya laporan)}
        {--sejak= : Hanya pesan sejak tanggal ini (YYYY-MM-DD)}
        {--isi-ukuran : Isi attachment_size/attachment_mime untuk berkas yang sudah ada}';

    protected $description = 'Pulihkan lampiran WhatsApp dari webhook_events dan lengkapi metadata lampiran';

    public function handle(WhatsappMessenger $messenger): int
    {
        $apply = (bool) $this->option('apply');
        $fillSize = (bool) $this->option('isi-ukuran');
        $disk = Storage::disk(WhatsappMessenger::MEDIA_DISK);
        $counts = ['dipulihkan' => 0, 'ukuran diisi' => 0, 'sudah lengkap' => 0, 'tanpa sumber' => 0, 'gagal' => 0];

        $query = Message::query()
            ->where('message_type', '!=', 'text')
            ->when($this->option('sejak'), fn ($q, $since) => $q->where('sent_at', '>=', $since))
            ->with('conversation')
            ->orderBy('id');

        foreach ($query->lazyById(200) as $message) {
            $exists = $message->attachment_path && $disk->exists($message->attachment_path);

            if ($exists) {
                if ($message->attachment_size !== null || ! $fillSize) {
                    $counts['sudah lengkap']++;

                    continue;
                }

                if ($apply) {
                    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($disk->path($message->attachment_path)) ?: null;
                    $message->update([
                        'attachment_size' => $disk->size($message->attachment_path),
                        'attachment_mime' => $message->attachment_mime ?? $mime,
                    ]);
                }
                $counts['ukuran diisi']++;

                continue;
            }

            $event = $message->external_message_id
                ? WebhookEvent::whereIn('type', ['incoming_chat', 'outgoing_chat'])
                    ->where('message_id', $message->external_message_id)
                    ->latest('id')
                    ->first()
                : null;
            $data = $event ? new WebhookData($event->data()) : null;

            if (! $data || ! $data->mediaBody() || ! $message->conversation) {
                $counts['tanpa sumber']++;

                continue;
            }

            if (! $apply) {
                $counts['dipulihkan']++;

                continue;
            }

            $stored = $messenger->storeMedia($message->conversation, $data);

            if ($stored['attachment_path'] === null) {
                $this->warn("Pesan #{$message->id}: gagal ({$stored['error']}).");
                $counts['gagal']++;

                continue;
            }

            $message->applyStoredMedia($stored);
            $counts['dipulihkan']++;
        }

        $this->table(['Hasil', 'Jumlah'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->line($apply ? 'Perubahan diterapkan.' : 'Dry-run: tidak ada yang diubah. Tambahkan --apply untuk menerapkan.');

        return self::SUCCESS;
    }
}

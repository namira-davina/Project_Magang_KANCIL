<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Services\Whatsapp\WhatsappMessenger;
use finfo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * URL bertanda tangan (TTL singkat) yang diambil BalesOtomatis saat mengirim lampiran petugas.
 * Hanya melayani berkas wa-outbox kiriman petugas, tidak pernah lampiran pemohon. {nama} hanya kosmetik
 * (nama berkas yang tampil di WhatsApp), tidak dipakai mencari berkas.
 */
class MediaGatewayController extends Controller
{
    public function __invoke(Request $request, Message $message, string $nama): Response
    {
        $disk = Storage::disk(WhatsappMessenger::MEDIA_DISK);

        abort_unless(
            $message->sender_type === 'petugas'
                && str_starts_with((string) $message->attachment_path, WhatsappMessenger::OUTBOX_PREFIX.'/')
                && $disk->exists($message->attachment_path),
            404,
        );

        Log::info('Lampiran diambil gateway WhatsApp.', ['message_id' => $message->id, 'ip' => $request->ip(), 'ua' => mb_substr((string) $request->userAgent(), 0, 120)]);

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($disk->path($message->attachment_path)) ?: 'application/octet-stream';

        return $disk->response($message->attachment_path, $message->attachment_name ?? basename($message->attachment_path), [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ], 'attachment');
    }
}

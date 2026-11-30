<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\ServiceTicket;
use App\Services\Tickets\TicketQueueService;
use App\Services\Whatsapp\OutgoingAttachment;
use App\Services\Whatsapp\WhatsappMessenger;
use finfo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Inbox percakapan WhatsApp dan simulasi: daftar thread, riwayat pesan, dan balas petugas.
 */
class PercakapanController extends Controller
{
    private const LIMIT = 100;

    /** MIME (hasil finfo) yang aman ditampilkan langsung di browser. */
    private const INLINE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];

    public function __construct(private readonly TicketQueueService $tickets) {}

    /** Tampilkan halaman inbox percakapan petugas. */
    public function index(Request $request)
    {
        return view('percakapan.index', [
            'threads' => $this->threadList(),
            'counts' => $this->counts(),
            'selectedId' => $request->integer('id') ?: null,
            'canReply' => $request->user()->hasRole('admin', 'petugas'),
        ]);
    }

    /** Polling daftar percakapan. */
    public function threads(): JsonResponse
    {
        return response()->json(['threads' => $this->threadList(), 'counts' => $this->counts()]);
    }

    /** Isi percakapan; pesan pemohon ditandai sudah dibaca. */
    public function messages(Conversation $conversation): JsonResponse
    {
        $conversation->messages()->where('sender_type', 'user')->where('is_read', false)->update(['is_read' => true]);

        $messages = $conversation->messages()
            ->with(['sender:id,name', 'faq:id,code'])
            ->orderBy('sent_at')->orderBy('id')
            ->get()
            ->map(fn (Message $m) => $this->presentMessage($m, $conversation));

        return response()->json([
            'conversation' => $this->presentThread($conversation->loadCount(['messages as unread_count' => fn ($q) => $q->where('sender_type', 'user')->where('is_read', false)])),
            'messages' => $messages,
        ]);
    }

    /** Petugas membalas dari dashboard; bot otomatis berhenti (ambil alih). */
    public function reply(Request $request, Conversation $conversation, WhatsappMessenger $messenger): JsonResponse
    {
        $validated = $request->validate([
            'pesan' => ['required', 'string', 'max:4000'],
        ], [
            'pesan.required' => 'Pesan wajib diisi.',
            'pesan.max' => 'Pesan maksimal 4.000 karakter.',
        ]);

        $this->tickets->assign($conversation, $request->user(), responded: true);

        $message = $messenger->queue($conversation, trim($validated['pesan']), 'petugas', $request->user()->id);

        return response()->json([
            'message' => $this->presentMessage($message->fresh(['sender:id,name']), $conversation),
            'conversation' => $this->presentThread($conversation->fresh()),
        ], 201);
    }

    public function takeover(Request $request, Conversation $conversation): JsonResponse
    {
        $this->tickets->assign($conversation, $request->user());

        return response()->json(['conversation' => $this->presentThread($conversation->fresh())]);
    }

    /** Kembalikan ke bot; bila ada tiket antrean terbuka, tiket diselesaikan dan pemohon diberi tahu. */
    public function release(Request $request, Conversation $conversation): JsonResponse
    {
        $this->tickets->guardOwnership($conversation, $request->user());

        if ($ticket = $conversation->serviceTickets()->open()->latest('id')->first()) {
            $this->tickets->resolve($ticket, $request->user());
        } else {
            $conversation->returnToBot(closeAll: true);
        }

        return response()->json(['conversation' => $this->presentThread($conversation->fresh())]);
    }

    /**
     * Petugas mengirim gambar/dokumen ke WhatsApp pemohon; teks = keterangan. Bot berhenti (ambil alih) seperti balas teks.
     */
    public function sendAttachment(Request $request, Conversation $conversation, WhatsappMessenger $messenger): JsonResponse
    {
        $request->validate([
            'berkas' => ['required', 'file', 'max:'.(int) (WhatsappMessenger::MAX_MEDIA_BYTES / 1024)],
            'keterangan' => ['nullable', 'string', 'max:1024'],
        ], [
            'berkas.required' => 'Pilih berkas yang akan dikirim.',
            'berkas.file' => 'Berkas gagal diunggah. Coba lagi.',
            'berkas.uploaded' => 'Berkas gagal diunggah (mungkin terlalu besar). Maksimal 10 MB.',
            'berkas.max' => 'Ukuran berkas maksimal 10 MB.',
            'keterangan.max' => 'Keterangan maksimal 1.024 karakter.',
        ]);

        if ($conversation->channel === 'whatsapp' && config('balesotomatis.channel') === 'waba') {
            throw ValidationException::withMessages(['berkas' => 'Kirim lampiran belum didukung untuk kanal WhatsApp resmi (WABA).']);
        }

        $file = $request->file('berkas');
        $mime = OutgoingAttachment::allowedMime($file);

        if ($mime === null) {
            throw ValidationException::withMessages(['berkas' => 'Jenis berkas tidak didukung. Gunakan JPG, PNG, WEBP, PDF, DOC/DOCX, atau XLS/XLSX.']);
        }

        if (str_starts_with($mime, 'image/') && $file->getSize() > OutgoingAttachment::MAX_IMAGE_BYTES) {
            throw ValidationException::withMessages(['berkas' => 'Ukuran gambar maksimal 5 MB.']);
        }

        $this->tickets->assign($conversation, $request->user(), responded: true);

        try {
            $message = $messenger->queueAttachment($conversation, $file, $mime, $request->input('keterangan'), $request->user()->id);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Lampiran gagal disimpan di server. Coba lagi.'], 500);
        }

        Log::info('Petugas mengirim lampiran.', ['user_id' => $request->user()->id, 'message_id' => $message->id, 'mime' => $mime, 'size' => $message->attachment_size]);

        return response()->json([
            'message' => $this->presentMessage($message->fresh(['sender:id,name']), $conversation),
            'conversation' => $this->presentThread($conversation->fresh()),
        ], 201);
    }

    /**
     * Lihat (inline) atau unduh lampiran dari disk privat (hanya pengguna yang login).
     * Inline hanya untuk gambar/PDF menurut isi berkas; lainnya selalu diunduh. ?unduh=1 memaksa unduh.
     */
    public function attachment(Request $request, Message $message): Response
    {
        $disk = Storage::disk(WhatsappMessenger::MEDIA_DISK);
        abort_unless($message->attachment_path && $disk->exists($message->attachment_path), 404);

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($disk->path($message->attachment_path)) ?: 'application/octet-stream';
        $name = WhatsappMessenger::safeName($message->attachment_name ?? $message->meta['media_name'] ?? null)
            ?? basename($message->attachment_path);
        $inline = ! $request->boolean('unduh') && in_array($mime, self::INLINE_MIMES, true);

        return $disk->response($message->attachment_path, $name, [
            // Yang tidak inline (SVG/HTML/Office/audio) selalu diunduh sebagai biner agar tidak pernah dirender browser.
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=600',
            'Content-Security-Policy' => $mime === 'application/pdf'
                ? "default-src 'none'; object-src 'self'"
                : "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ], $inline ? 'inline' : 'attachment');
    }

    /** 100 percakapan terbaru + semua yang perlu petugas (tidak boleh hilang dari daftar walau sudah lama). */
    private function threadList(): array
    {
        $base = fn () => Conversation::query()
            ->with(['openTicket', 'assignedPetugas:id,name'])
            ->withCount(['messages as unread_count' => fn ($q) => $q->where('sender_type', 'user')->where('is_read', false)])
            ->addSelect([
                'last_text' => Message::select('message_text')
                    ->whereColumn('conversation_id', 'conversations.id')
                    ->orderByDesc('sent_at')->orderByDesc('id')->limit(1),
                'last_type' => Message::select('message_type')
                    ->whereColumn('conversation_id', 'conversations.id')
                    ->orderByDesc('sent_at')->orderByDesc('id')->limit(1),
            ])
            ->orderByDesc('last_message_at')->orderByDesc('id');

        $latest = $base()->limit(self::LIMIT)->get();
        $needOfficer = $base()
            ->whereIn('conversation_mode', [Conversation::MODE_WAITING, Conversation::MODE_HUMAN])
            ->whereNotIn('id', $latest->modelKeys())
            ->get();

        $positions = $this->tickets->positions();

        return $latest->concat($needOfficer)
            ->map(fn (Conversation $c) => $this->presentThread($c, $positions))
            ->all();
    }

    private function counts(): array
    {
        $byMode = Conversation::selectRaw('conversation_mode, COUNT(*) as total')->groupBy('conversation_mode')->pluck('total', 'conversation_mode');

        return [
            'all' => (int) $byMode->sum(),
            'bot' => (int) ($byMode[Conversation::MODE_BOT] ?? 0),
            'human' => (int) (($byMode[Conversation::MODE_WAITING] ?? 0) + ($byMode[Conversation::MODE_HUMAN] ?? 0)),
            'queue' => ServiceTicket::where('status', ServiceTicket::WAITING)->count(),
        ];
    }

    /** @param  array<int, int>|null  $positions  posisi antrean per id tiket (null = hitung untuk tiket ini saja) */
    private function presentThread(Conversation $c, ?array $positions = null): array
    {
        $ticket = $c->relationLoaded('openTicket') ? $c->openTicket : $c->openTicket()->first();

        $name = $c->user_name ?: ($c->whatsapp_number ? self::formatPhone($c->whatsapp_number) : 'Kontak WhatsApp');
        [$badge, $class, $header] = match ($c->conversation_mode) {
            Conversation::MODE_WAITING => ['Menunggu Petugas', 'waiting', 'Perlu Petugas'],
            Conversation::MODE_HUMAN => ['Sedang Ditangani', 'agent', 'Sedang Ditangani'],
            Conversation::MODE_CLOSED => ['Selesai', 'success', 'Selesai'],
            default => ['Bot Terjawab', 'bot', 'Otomatis Bot'],
        };

        return [
            'id' => $c->id,
            'name' => $name,
            'phone' => $c->whatsapp_number ? self::formatPhone($c->whatsapp_number) : ($c->wa_chat_id ?? '-'),
            'initial' => self::initials($name),
            'preview' => Str::limit((string) ($c->last_text ?? self::mediaLabel($c->last_type) ?? ''), 80),
            'time' => self::shortTime($c->last_message_at),
            'mode' => $c->conversation_mode,
            'badge' => $badge,
            'badge_class' => $class,
            'header_badge' => $header,
            'filter' => in_array($c->conversation_mode, [Conversation::MODE_WAITING, Conversation::MODE_HUMAN], true) ? 'human' : 'bot',
            'code' => '#'.$c->displayCode(),
            'unread' => (int) ($c->unread_count ?? 0),
            'paused_until' => $c->bot_paused_until?->format('H:i'),
            'assigned_to' => $c->assigned_to,
            'assigned_name' => $c->assigned_to ? $c->assignedPetugas?->name : null,
            'ticket' => $ticket ? [
                'id' => $ticket->id,
                'number' => $ticket->ticket_number,
                'queue_no' => $ticket->queue_no,
                'status' => $ticket->status,
                'position' => $positions !== null ? ($positions[$ticket->id] ?? null) : $this->tickets->position($ticket),
                'queued_ts' => $ticket->queued_at?->getTimestamp(),
            ] : null,
        ];
    }

    private function presentMessage(Message $m, Conversation $c): array
    {
        $sender = match ($m->sender_type) {
            'user' => $c->user_name ?: 'Pemohon',
            'bot' => 'Bot KANCIL SAPA',
            'ai' => 'AI KANCIL SAPA',
            'petugas' => 'Petugas'.($m->sender?->name ? ': '.$m->sender->name : ''),
            default => 'Sistem',
        };

        $text = $m->message_text;

        if (($text === null || $text === '') && ($m->meta['blank'] ?? false)) {
            $text = '[Pesan WhatsApp tidak terbaca]';
        } elseif ($text === null && $m->message_type !== 'text') {
            $text = self::mediaLabel($m->message_type);
        }

        return [
            'id' => $m->id,
            'sender_type' => $m->sender_type,
            'sender' => $sender,
            'text' => (string) $text,
            'time' => $m->sent_at?->setTimezone(config('app.timezone'))->format('H:i'),
            'date' => $m->sent_at ? self::dateLabel($m->sent_at) : null,
            'caption' => (string) $m->message_text,
            'attachment_url' => $m->attachment_path ? route('lampiran', $m) : null,
            'attachment' => $m->message_type !== 'text' && ! ($m->meta['blank'] ?? false) ? [
                'url' => $m->attachment_path ? route('lampiran', $m) : null,
                'download_url' => $m->attachment_path ? route('lampiran', [$m, 'unduh' => 1]) : null,
                'kind' => $m->attachmentKind(),
                'name' => $m->attachment_name ?? $m->meta['media_name'] ?? null,
                'size' => $m->attachment_size,
                'available' => (bool) $m->attachment_path,
            ] : null,
            'delivery_status' => $m->delivery_status,
            'delivery_error' => $m->delivery_status === 'failed' ? $m->delivery_error : null,
            'faq_code' => $m->faq?->code,
        ];
    }

    private static function mediaLabel(?string $type): ?string
    {
        return match ($type) {
            null, 'text' => null,
            'image' => '[Foto]', 'document' => '[Dokumen]', 'audio' => '[Pesan suara]', default => '[Lampiran]',
        };
    }

    public static function formatPhone(string $digits): string
    {
        if (str_starts_with($digits, '62') && strlen($digits) >= 10) {
            $rest = substr($digits, 2);

            return '+62 '.substr($rest, 0, 3).'-'.rtrim(chunk_split(substr($rest, 3), 4, '-'), '-');
        }

        return $digits;
    }

    private static function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim(preg_replace('/[^\p{L}\s]/u', '', $name))) ?: []));

        if ($parts === []) {
            return 'WA';
        }

        $second = isset($parts[1]) ? mb_substr($parts[1], 0, 1) : mb_substr($parts[0], 1, 1);

        return mb_strtoupper(mb_substr($parts[0], 0, 1).$second);
    }

    private static function shortTime(?Carbon $at): string
    {
        if (! $at) {
            return '';
        }

        return $at->isToday() ? $at->format('H:i') : $at->translatedFormat('d M');
    }

    private static function dateLabel(Carbon $at): string
    {
        if ($at->isToday()) {
            return 'Hari ini, '.$at->translatedFormat('d F Y');
        }

        if ($at->isYesterday()) {
            return 'Kemarin, '.$at->translatedFormat('d F Y');
        }

        return $at->translatedFormat('l, d F Y');
    }
}

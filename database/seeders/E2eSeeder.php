<?php

namespace Database\Seeders;

use App\Models\BotReview;
use App\Models\Complaint;
use App\Models\ComplaintCategory;
use App\Models\Conversation;
use App\Models\Faq;
use App\Models\ServiceTicket;
use App\Services\Bot\BotScript;
use App\Services\Tickets\TicketQueueService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data uji E2E dashboard (Playwright, tests/e2e). Hanya dipakai lewat
 * `php artisan migrate:fresh --seed --seeder=Database\\Seeders\\E2eSeeder` pada database SQLite khusus E2E.
 * Tidak pernah dijalankan oleh DatabaseSeeder biasa.
 */
class E2eSeeder extends Seeder
{
    private int $seq = 0;

    public function run(TicketQueueService $tickets): void
    {
        abort_if(app()->isProduction(), 500, 'E2eSeeder tidak boleh dijalankan di production.');

        $this->call(DatabaseSeeder::class);

        // Seperti prod 20 Nov: 61 FAQ inventaris terverifikasi; dari FAQ baru, admin sudah memverifikasi PSP-014 (Rusak),
        // PSP-013/015/016 masih perlu verifikasi (jawaban menu-nya = Pesan 5).
        Faq::whereNotIn('code', ['PSP-013', 'PSP-015', 'PSP-016'])->update(['verification_status' => 'terverifikasi', 'is_active' => true]);

        // Antrean: 1 menunggu (untuk Ambil + Jadikan Pengaduan), 1 dari kemarin yang diambil hari ini (tidak boleh
        // menggelembungkan rata-rata), 1 hari ini yang diambil setelah 2 menit.
        $waiting = $this->ticket($tickets, 'Pemohon E2E Antre', now()->subMinute(), 'Petugas customer care kurang ramah saat memberi informasi');
        $this->ticket($tickets, 'Pemohon E2E Kemarin', now()->subDay()->setTime(15, 0), 'Pertanyaan kemarin sore')
            ->update(['status' => ServiceTicket::HANDLING, 'taken_at' => now()->subSeconds(30)]);
        $this->ticket($tickets, 'Pemohon E2E Cepat', now()->subMinutes(3), 'Pertanyaan cepat')
            ->update(['status' => ServiceTicket::HANDLING, 'taken_at' => now()->subMinute()]);

        // 13 pengaduan (lebih dari 1 halaman = 10) dengan 4 kategori dan 3 status.
        $categories = collect(BotScript::COMPLAINT_CATEGORIES)
            ->map(fn ($c) => ComplaintCategory::where('name', $c[0])->value('id'))->values();
        $statuses = ['Menunggu', 'Diproses', 'Selesai'];

        for ($i = 1; $i <= 13; $i++) {
            Complaint::create([
                'ticket_number' => sprintf('ADU-%s-%04d', now()->format('Ym'), $i),
                'category_id' => $categories[($i - 1) % 4],
                'user_name' => "Pelapor E2E {$i}",
                'whatsapp_number' => '62812000099'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'complaint_text' => "Isi pengaduan uji nomor {$i}.",
                'status' => $statuses[($i - 1) % 3],
                'priority' => BotScript::COMPLAINT_CATEGORIES[(string) ((($i - 1) % 4) + 1)][1],
                'escalation_level' => 1,
                'submitted_at' => now()->subMinutes(100 - $i),
            ]);
        }

        $this->seedOutsideHoursAnswers();
        $this->seedBotReviews();

        $this->command?->info("E2E siap: tiket menunggu {$waiting->ticket_number}, 13 pengaduan, admin/password.");
    }

    /**
     * Jawaban dengan tanggal tetap (Maret 2026) untuk uji statistik "dijawab di luar jam kerja" di laporan:
     * Sabtu 7 Mar malam (3 jawaban: AI, bot FAQ, petugas), Senin 9 Mar 10.00 (jam kerja) dan 17.30 (tutup).
     */
    private function seedOutsideHoursAnswers(): void
    {
        $faqId = Faq::value('id');
        $chat = Conversation::create([
            'wa_chat_id' => '628120000777@s.whatsapp.net',
            'whatsapp_number' => '628120000777',
            'user_name' => 'Pemohon E2E Luar Jam',
            'channel' => 'whatsapp',
            'conversation_mode' => Conversation::MODE_CLOSED,
            'started_at' => '2026-03-07 20:00:00',
            'last_message_at' => '2026-03-09 17:30:00',
        ]);

        foreach ([
            ['user', '2026-03-07 20:59:00', null],
            ['ai', '2026-03-07 21:00:00', null],
            ['bot', '2026-03-07 22:00:00', $faqId],
            ['petugas', '2026-03-07 23:00:00', null],
            ['ai', '2026-03-09 10:00:00', null],
            ['ai', '2026-03-09 17:30:00', null],
        ] as [$sender, $at, $faq]) {
            $chat->messages()->create(['sender_type' => $sender, 'message_text' => 'Data uji E2E', 'faq_id' => $faq, 'sent_at' => $at]);
        }
    }

    /**
     * Bot ratings for the "Ulasan Bot" page and dashboard card (tests/e2e/ulasan-bot.spec.js):
     * 17 rated reviews (average 69/17 = 4,1; more than one page of 15) and 2 unanswered prompts,
     * on three conversations with an old last message (outside "Percakapan Terbaru").
     */
    private function seedBotReviews(): void
    {
        $chats = collect(['Pemohon Ulasan A', 'Pemohon Ulasan B', 'Pemohon Ulasan C'])->map(fn (string $name, int $i) => Conversation::create([
            'wa_chat_id' => "62812000066{$i}@s.whatsapp.net",
            'whatsapp_number' => "62812000066{$i}",
            'user_name' => $name,
            'channel' => 'whatsapp',
            'conversation_mode' => Conversation::MODE_BOT,
            'started_at' => '2026-02-01 09:00:00',
            'last_message_at' => '2026-02-01 09:00:00',
        ]));

        $ratings = [5, 5, 4, 5, 3, 4, 5, 2, 4, 5, 1, 4, 5, 3, 5, 4, 5];
        $comments = [1 => 'Jawaban bot cepat dan jelas', 8 => 'Informasinya kurang lengkap', 11 => 'Menunya membingungkan', 17 => 'Sangat membantu, terima kasih'];

        foreach ($ratings as $i => $rating) {
            $n = $i + 1;
            $at = now()->subHours(40 - $n);
            $chat = $chats[$i % 3];

            BotReview::create([
                'conversation_id' => $chat->id,
                'whatsapp_number' => $chat->whatsapp_number,
                'trigger' => $n % 2 ? BotReview::TRIGGER_SESSION : BotReview::TRIGGER_TICKET,
                'status' => BotReview::DONE,
                'rating' => $rating,
                'comment' => $comments[$n] ?? null,
                'session_no' => 3,
                'prompted_at' => $at,
                'expires_at' => $at->copy()->addDay(),
                'rated_at' => $at->copy()->addMinute(),
                'completed_at' => $at->copy()->addMinutes(2),
            ]);
        }

        foreach ([BotReview::IGNORED, BotReview::SKIPPED] as $status) {
            BotReview::create([
                'conversation_id' => $chats[0]->id,
                'whatsapp_number' => $chats[0]->whatsapp_number,
                'trigger' => BotReview::TRIGGER_SESSION,
                'status' => $status,
                'session_no' => 6,
                'prompted_at' => now()->subHours(2),
                'expires_at' => now()->addHours(22),
                'completed_at' => now()->subHour(),
            ]);
        }
    }

    private function ticket(TicketQueueService $tickets, string $name, Carbon $at, string $question): ServiceTicket
    {
        $n = ++$this->seq;
        $chat = Conversation::create([
            'wa_chat_id' => "62812000088{$n}@s.whatsapp.net",
            'whatsapp_number' => "62812000088{$n}",
            'user_name' => $name,
            'channel' => 'whatsapp',
            'conversation_mode' => Conversation::MODE_WAITING,
            'started_at' => $at,
            'last_message_at' => $at,
        ]);

        Carbon::setTestNow($at);
        [$ticket] = $tickets->open($chat, null, $question);
        Carbon::setTestNow();

        return $ticket->fresh();
    }
}

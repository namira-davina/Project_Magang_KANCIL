<?php

namespace Tests\Feature;

use App\Models\BotReview;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Bot\BotScript;
use App\Services\Reviews\BotReviewService;
use App\Services\Tickets\TicketQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BotHelpers;
use Tests\TestCase;

/**
 * When the rating prompt is sent: ticket resolved by an officer, or a served bot session that went idle.
 * Anti-spam: once every N ended sessions, never again after a rating, one pending prompt at a time.
 */
class BotReviewTriggerTest extends TestCase
{
    use BotHelpers, RefreshDatabase;

    private User $officer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atOfficeHours();
        $this->configureIntegration('laravel');
        $this->seedFaqs();
        $this->fakeApis();
        $this->officer = User::create([
            'name' => 'Petugas', 'username' => 'petugas', 'email' => 'petugas@example.com',
            'password' => 'password', 'role' => 'petugas', 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** One service session: applicant asks for an officer, the officer replies, then resolves the ticket. */
    private function ticketSession(bool $notify = true, bool $officerReplied = true): ServiceTicket
    {
        $this->reply('Halo');
        $this->reply('88');
        $ticket = ServiceTicket::where('conversation_id', $this->chat->id)->open()->sole();

        if ($officerReplied) {
            app(TicketQueueService::class)->assign($this->chat->fresh(), $this->officer, responded: true);
        }

        app(TicketQueueService::class)->resolve($ticket->fresh(), $this->officer, $notify);
        Carbon::setTestNow(now()->addMinute());

        return $ticket;
    }

    /** One bot session that served an answer, then went idle past the session timeout and maintenance ran. */
    private function idleServedSession(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $this->idle();
    }

    private function idle(int $minutes = 31): void
    {
        Carbon::setTestNow(now()->addMinutes($minutes));
        $this->artisan('kancil:pemeliharaan')->assertSuccessful();
    }

    /** Conversation that already ended $sessions sessions (the next ended session may be the N-th). */
    private function chatWithSessions(int $sessions, array $attributes = []): Conversation
    {
        $this->chat = $this->startChat($attributes);
        $this->chat->forceFill(['review_sessions' => $sessions])->save();

        return $this->chat;
    }

    private function promptsSent(): int
    {
        return Message::where('message_text', BotScript::reviewPrompt())->count();
    }

    // ------------------------------------------------------------ ticket resolved

    public function test_prompt_is_sent_only_on_every_third_resolved_ticket(): void
    {
        $this->ticketSession();
        $this->ticketSession();
        $this->assertSame(0, BotReview::count());
        $this->assertSame(2, $this->chat->fresh()->review_sessions);

        $ticket = $this->ticketSession();

        $review = BotReview::sole();
        $this->assertSame(BotReview::TRIGGER_TICKET, $review->trigger);
        $this->assertSame($ticket->id, $review->service_ticket_id);
        $this->assertSame(3, $review->session_no);
        $this->assertSame('6281234567890', $review->whatsapp_number);
        $this->assertSame(BotReview::WAITING, $review->status);
        $this->assertSame(1, $this->promptsSent());

        // Closing message first, then the prompt, both delivered to WhatsApp.
        $sent = array_column($this->sentWhatsappTexts(), 'message');
        $this->assertSame(BotScript::reviewPrompt(), end($sent));
        $this->assertSame(BotScript::ticketResolved(), prev($sent));

        $prompt = Message::where('message_text', BotScript::reviewPrompt())->sole();
        $this->assertSame('bot', $prompt->sender_type);
        $this->assertSame(['RATING-ASK'], $prompt->meta['codes']);
        $this->assertSame($review->id, $prompt->meta['review_id']);
    }

    public function test_resolve_without_closing_message_or_to_complaint_does_not_count(): void
    {
        $this->ticketSession(notify: false);

        $this->assertSame(0, $this->chat->fresh()->review_sessions);
        $this->assertSame(0, BotReview::count());
    }

    public function test_ticket_closed_without_any_officer_reply_does_not_count(): void
    {
        $this->ticketSession(officerReplied: false);

        $this->assertSame(0, $this->chat->fresh()->review_sessions);
    }

    public function test_release_to_bot_after_officer_reply_counts(): void
    {
        $this->actingAs($this->officer);
        $this->chatWithSessions(2);
        $this->reply('Halo');
        $this->reply('88');

        $this->postJson(route('percakapan.balas', $this->chat), ['pesan' => 'Baik, kami bantu.'])->assertCreated();
        $this->postJson(route('percakapan.kembalikan', $this->chat))->assertOk();

        $this->assertSame(1, BotReview::count());
    }

    public function test_ticket_to_complaint_via_dashboard_does_not_count(): void
    {
        $this->actingAs($this->officer);
        $this->reply('Halo');
        $this->reply('88');
        $ticket = ServiceTicket::sole();

        $this->postJson(route('antrean.pengaduan', $ticket), ['kategori' => '1', 'isi' => 'Pelayanan loket sangat lama.'])->assertCreated();

        $this->assertSame(0, $this->chat->fresh()->review_sessions);
    }

    public function test_resolve_from_dashboard_endpoint_triggers_prompt_on_third_session(): void
    {
        $this->actingAs($this->officer);
        $this->chatWithSessions(2);
        $this->reply('Halo');
        $this->reply('88');

        $this->postJson(route('antrean.ambil', ServiceTicket::sole()))->assertOk();
        $this->postJson(route('percakapan.balas', $this->chat), ['pesan' => 'Silakan datang ke loket 3.'])->assertCreated();
        $this->postJson(route('antrean.selesai', ServiceTicket::sole()))->assertOk();

        $this->assertSame(1, BotReview::count());
        $this->assertSame(1, $this->promptsSent());
    }

    // ------------------------------------------------------------ anti-spam

    public function test_number_that_already_rated_is_never_asked_again(): void
    {
        foreach (range(1, 3) as $i) {
            $this->ticketSession();
        }
        $this->reply('5');
        $this->reply('0');

        foreach (range(1, 6) as $i) {
            $this->ticketSession();
        }

        $this->assertSame(1, BotReview::count());
        $this->assertSame(9, $this->chat->fresh()->review_sessions);
    }

    public function test_rating_from_same_number_in_another_conversation_counts_as_reviewed(): void
    {
        $old = Conversation::create(['wa_chat_id' => '123@lid', 'whatsapp_number' => '6281234567890', 'channel' => 'whatsapp']);
        BotReview::create([
            'conversation_id' => $old->id, 'whatsapp_number' => '6281234567890', 'trigger' => 'ticket',
            'status' => BotReview::DONE, 'rating' => 4, 'prompted_at' => now()->subMonth(), 'expires_at' => now()->subMonth()->addDay(),
            'rated_at' => now()->subMonth(),
        ]);

        foreach (range(1, 3) as $i) {
            $this->ticketSession();
        }

        $this->assertSame(1, BotReview::count());
    }

    public function test_skipped_prompt_is_offered_again_after_next_n_sessions(): void
    {
        foreach (range(1, 3) as $i) {
            $this->ticketSession();
        }
        $this->reply('0');

        foreach (range(1, 2) as $i) {
            $this->ticketSession();
        }
        $this->assertSame(1, BotReview::count());

        $this->ticketSession();

        $this->assertSame(2, BotReview::count());
        $this->assertSame([BotReview::SKIPPED, BotReview::WAITING], BotReview::orderBy('id')->pluck('status')->all());
        $this->assertSame(6, BotReview::latest('id')->first()->session_no);
    }

    public function test_pending_prompt_is_not_duplicated(): void
    {
        $this->chatWithSessions(2);
        $this->ticketSession();
        $this->assertSame(1, BotReview::count());

        // Prompt still pending; force the counter to another multiple of N.
        $this->chat->forceFill(['review_sessions' => 5])->save();
        $this->chat->update(['conversation_mode' => Conversation::MODE_BOT]);
        app(BotReviewService::class)->sessionEnded($this->chat->fresh(), BotReview::TRIGGER_SESSION);

        $this->assertSame(1, BotReview::count());
        $this->assertSame(6, $this->chat->fresh()->review_sessions);
    }

    public function test_served_session_is_counted_when_applicant_writes_again_after_timeout(): void
    {
        BotSetting::create(['setting_key' => 'review_every_sessions', 'setting_value' => '1']);

        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');

        Carbon::setTestNow(now()->addMinutes(31));
        $replies = $this->say('Halo');

        $this->assertSame([], $replies, 'The rating prompt is the reply to the first message after the timeout.');
        $this->assertSame(1, $this->promptsSent());
        $this->assertSame(1, BotReview::count());
        $this->assertSame(1, $this->chat->fresh()->review_sessions);

        $this->artisan('kancil:pemeliharaan')->assertSuccessful();
        $this->assertSame(1, $this->chat->fresh()->review_sessions, 'Maintenance must not count the same session twice.');
    }

    public function test_session_already_counted_by_maintenance_is_not_counted_again_on_new_message(): void
    {
        BotSetting::create(['setting_key' => 'review_every_sessions', 'setting_value' => '1']);

        $this->idleServedSession();
        $this->assertSame(1, $this->chat->fresh()->review_sessions);

        Carbon::setTestNow(now()->addMinutes(31));
        $this->say('Halo');

        $this->assertSame(1, $this->chat->fresh()->review_sessions);
    }

    public function test_every_sessions_setting_is_respected(): void
    {
        BotSetting::create(['setting_key' => 'review_every_sessions', 'setting_value' => '1']);

        $this->ticketSession();

        $this->assertSame(1, BotReview::count());
    }

    public function test_window_hours_setting_sets_expiry(): void
    {
        BotSetting::create(['setting_key' => 'review_every_sessions', 'setting_value' => '1']);
        BotSetting::create(['setting_key' => 'review_window_hours', 'setting_value' => '6']);

        $this->ticketSession();

        $review = BotReview::sole();
        $this->assertEquals($review->prompted_at->copy()->addHours(6), $review->expires_at);
    }

    public function test_disabled_feature_neither_counts_nor_prompts(): void
    {
        BotSetting::create(['setting_key' => 'review_enabled', 'setting_value' => '0']);

        foreach (range(1, 3) as $i) {
            $this->ticketSession();
        }
        $this->idleServedSession();

        $this->assertSame(0, BotReview::count());
        $this->assertSame(0, $this->chat->fresh()->review_sessions);
    }

    public function test_opsi_a_engine_never_prompts(): void
    {
        config(['kancil.bot_engine' => 'balesotomatis']);
        $this->chatWithSessions(2, ['session_state' => ['served' => true], 'last_inbound_at' => now()]);

        $this->assertNull(app(BotReviewService::class)->sessionEnded($this->chat, BotReview::TRIGGER_TICKET));
        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertSame(0, app(BotReviewService::class)->closeIdleSessions());
        $this->assertSame(0, BotReview::count());
    }

    // ------------------------------------------------------------ idle bot session

    public function test_served_idle_sessions_count_and_third_one_prompts(): void
    {
        $this->idleServedSession();
        $this->idleServedSession();
        $this->assertSame(2, $this->chat->fresh()->review_sessions);
        $this->assertSame(0, BotReview::count());

        $this->idleServedSession();

        $review = BotReview::sole();
        $this->assertSame(BotReview::TRIGGER_SESSION, $review->trigger);
        $this->assertNull($review->service_ticket_id);
        $this->assertSame(1, $this->promptsSent());
        $this->assertSame(BotScript::reviewPrompt(), last($this->sentWhatsappTexts())['message']);

        // The applicant answers hours later (session expired): the answer is still taken.
        Carbon::setTestNow(now()->addHours(2));
        $this->assertSame(['RATING-4'], $this->reply('4')->codes);
    }

    public function test_served_flag_survives_returning_to_main_menu(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $this->reply('0');
        $this->reply('Halo');
        $this->idle();

        $this->assertSame(1, $this->chat->fresh()->review_sessions);
    }

    public function test_message_arriving_while_maintenance_runs_keeps_the_session_open(): void
    {
        $this->chatWithSessions(2);
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $staleSnapshot = $this->chat->fresh();
        Carbon::setTestNow(now()->addMinutes(31));
        $this->say('Halo'); // new message after the job loaded the conversation: it counts the expired session itself

        $this->assertNull(app(BotReviewService::class)->sessionEnded($staleSnapshot, BotReview::TRIGGER_SESSION, endedAt: $staleSnapshot->last_inbound_at));
        $this->assertSame(3, $this->chat->fresh()->review_sessions, 'The stale maintenance run must not count the session a second time.');
        $this->assertSame(1, BotReview::count());
    }

    public function test_many_idle_conversations_are_all_counted(): void
    {
        $rows = [];

        foreach (range(1, 1005) as $i) {
            $rows[] = [
                'wa_chat_id' => "62899{$i}@s.whatsapp.net", 'whatsapp_number' => "62899{$i}", 'channel' => 'whatsapp',
                'conversation_mode' => Conversation::MODE_BOT, 'session_state' => json_encode(['served' => true]),
                'last_inbound_at' => now()->subMinutes(40), 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            Conversation::insert($chunk);
        }

        $this->assertSame(1005, app(BotReviewService::class)->closeIdleSessions());
        $this->assertSame(0, Conversation::where('review_sessions', 0)->count());
    }

    public function test_idle_session_is_counted_only_once(): void
    {
        $this->idleServedSession();
        $this->idle(5);
        $this->idle(60);

        $this->assertSame(1, $this->chat->fresh()->review_sessions);
    }

    public function test_session_that_served_nothing_is_not_counted(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->idle();

        $this->assertSame(0, $this->chat->fresh()->review_sessions);
        $this->assertNotNull($this->chat->fresh()->review_counted_at, 'Marked as processed so it is not scanned again.');
    }

    public function test_session_still_active_is_not_counted(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $this->idle(10);

        $this->assertSame(0, $this->chat->fresh()->review_sessions);

        $this->idle(25);
        $this->assertSame(1, $this->chat->fresh()->review_sessions);
    }

    public function test_old_idle_sessions_are_not_backfilled(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $this->idle(60 * 4);

        $this->assertSame(0, $this->chat->fresh()->review_sessions);
    }

    public function test_abandoned_complaint_draft_session_is_not_counted(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $this->chat->update(['session_state' => array_merge($this->chat->fresh()->session_state, ['pgd' => 'PGD-04'])]);
        $this->idle();

        $this->assertSame(0, $this->chat->fresh()->review_sessions);
    }

    public function test_conversation_waiting_for_officer_is_not_counted_as_idle_session(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $this->reply('1');
        $this->assertSame(Conversation::MODE_WAITING, $this->chat->fresh()->conversation_mode);

        $this->idle();

        $this->assertSame(0, $this->chat->fresh()->review_sessions);
    }

    public function test_session_ended_by_ticket_is_not_counted_again_when_idle(): void
    {
        $this->reply('Halo');
        $this->reply('88');
        $ticket = ServiceTicket::sole();
        // While waiting, the applicant browses the menu and gets an answer (served) in the same session.
        $this->say('0');
        $this->reply('1');
        $this->reply('2');
        app(TicketQueueService::class)->assign($this->chat->fresh(), $this->officer, responded: true);
        app(TicketQueueService::class)->resolve($ticket->fresh(), $this->officer);

        $this->idle();

        $this->assertSame(1, $this->chat->fresh()->review_sessions);
    }

    public function test_rating_exchange_itself_is_not_a_new_served_session(): void
    {
        $this->chatWithSessions(2);
        $this->idleServedSession();
        $this->reply('5');
        $this->reply('Mantap');

        $this->idle();

        $this->assertSame(3, $this->chat->fresh()->review_sessions);
    }

    public function test_no_ticket_prompt_while_applicant_fills_a_form(): void
    {
        $this->chatWithSessions(2);
        $this->reply('Halo');
        $this->reply('88');
        $ticket = ServiceTicket::sole();
        // Applicant leaves the queue view (0) and starts a passport status lookup before the officer closes the ticket.
        $this->say('0');
        $this->reply('1');
        $this->reply('11');
        $this->assertTrue($this->chat->fresh()->session_state['status']);

        app(TicketQueueService::class)->assign($this->chat->fresh(), $this->officer, responded: true);
        app(TicketQueueService::class)->resolve($ticket->fresh(), $this->officer);

        $this->assertSame(3, $this->chat->fresh()->review_sessions, 'Session counted');
        $this->assertSame(0, BotReview::count(), 'but no prompt in the middle of a form.');
    }

    // ------------------------------------------------------------ expiry

    public function test_maintenance_closes_unanswered_prompts(): void
    {
        $this->chat = $this->startChat();
        $base = ['conversation_id' => $this->chat->id, 'trigger' => 'session', 'prompted_at' => now()];
        $waiting = BotReview::create($base + ['status' => BotReview::WAITING, 'expires_at' => now()->addMinutes(10)]);
        $rated = BotReview::create($base + ['status' => BotReview::RATED, 'rating' => 4, 'expires_at' => now()->addMinutes(10)]);
        $fresh = BotReview::create($base + ['status' => BotReview::WAITING, 'expires_at' => now()->addHours(5)]);

        Carbon::setTestNow(now()->addMinutes(15));
        $this->artisan('kancil:pemeliharaan')->expectsOutputToContain('ajakan rating ditutup: 2')->assertSuccessful();

        $this->assertSame(BotReview::IGNORED, $waiting->fresh()->status);
        $this->assertSame(BotReview::DONE, $rated->fresh()->status);
        $this->assertSame(4, $rated->fresh()->rating);
        $this->assertSame(BotReview::WAITING, $fresh->fresh()->status);
    }

    // ------------------------------------------------------------ full WhatsApp pipeline

    public function test_webhook_answer_to_prompt_is_recorded_and_thanked_on_whatsapp(): void
    {
        $this->chatWithSessions(2);
        $this->ticketSession();
        $review = BotReview::sole();

        $this->postWebhook($this->incomingPayload(['message_body' => '5']))->assertOk();
        $this->postWebhook($this->incomingPayload(['message_body' => 'Petugasnya ramah dan cepat']))->assertOk();

        $review->refresh();
        $this->assertSame(5, $review->rating);
        $this->assertSame('Petugasnya ramah dan cepat', $review->comment);
        $this->assertSame(BotReview::DONE, $review->status);
        $this->assertSame(BotScript::reviewThanks(), last($this->sentWhatsappTexts())['message']);
    }

    public function test_simulation_command_can_answer_prompt(): void
    {
        $this->chat = Conversation::create([
            'wa_chat_id' => 'simulasi:6280000000099', 'whatsapp_number' => '6280000000099', 'channel' => 'simulasi', 'started_at' => now(),
        ]);
        $this->chat->forceFill(['review_sessions' => 2])->save();
        $this->reply('Halo');
        $this->reply('88');
        app(TicketQueueService::class)->assign($this->chat->fresh(), $this->officer, responded: true);
        app(TicketQueueService::class)->resolve(ServiceTicket::sole(), $this->officer);

        $this->artisan('kancil:simulasi', ['pesan' => '3', '--nomor' => '6280000000099'])
            ->expectsOutputToContain('RATING-3')->assertSuccessful();

        $this->assertSame(3, BotReview::sole()->rating);
    }
}

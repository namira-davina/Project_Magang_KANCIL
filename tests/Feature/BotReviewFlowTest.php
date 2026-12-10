<?php

namespace Tests\Feature;

use App\Models\BotReview;
use App\Models\ServiceTicket;
use App\Services\Bot\BotScript;
use App\Services\Reviews\BotReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BotHelpers;
use Tests\TestCase;

/**
 * Applicant side of the rating prompt: rating 1-5, optional comment, skip, ignore (message handled normally),
 * expiry, and the "served" flag that makes a bot session count towards the prompt.
 */
class BotReviewFlowTest extends TestCase
{
    use BotHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atOfficeHours();
        $this->configureIntegration('laravel');
        $this->seedFaqs();
        $this->fakeApis();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prompt(array $overrides = []): BotReview
    {
        $this->chat ??= $this->startChat();

        return BotReview::create(array_merge([
            'conversation_id' => $this->chat->id,
            'whatsapp_number' => $this->chat->whatsapp_number,
            'trigger' => BotReview::TRIGGER_SESSION,
            'status' => BotReview::WAITING,
            'session_no' => 3,
            'prompted_at' => now(),
            'expires_at' => now()->addDay(),
        ], $overrides));
    }

    // ------------------------------------------------------------ served flag

    public function test_answer_shown_marks_session_as_served(): void
    {
        $this->reply('Halo');
        $this->assertFalse($this->chat->fresh()->session_state['served'] ?? false, 'Main menu alone does not serve.');

        $this->reply('1');
        $this->assertFalse($this->chat->fresh()->session_state['served'] ?? false, 'Submenu alone does not serve.');

        $this->reply('2');
        $this->assertTrue($this->chat->fresh()->session_state['served']);
    }

    public function test_invalid_input_and_greeting_do_not_mark_session_as_served(): void
    {
        $this->reply('Halo');
        $this->reply('abc');
        $this->reply('selamat pagi');

        $this->assertFalse($this->chat->fresh()->session_state['served'] ?? false);
    }

    public function test_submitted_complaint_marks_session_as_served(): void
    {
        $reply = $this->complaintFlow(['1', 'Budi', '1', 'Antrean pembuatan paspor sangat lama sekali hari ini.', '2', '1']);

        $this->assertContains('PGD-08', $reply->codes);
        $this->assertTrue($this->chat->fresh()->session_state['served']);
    }

    public function test_complaint_draft_in_progress_is_not_a_served_session(): void
    {
        $this->complaintFlow(['1', 'Budi']);

        $state = $this->chat->fresh()->session_state;
        $this->assertFalse(BotReviewService::servedInSession($state));
    }

    // ------------------------------------------------------------ rating + comment

    public function test_rating_then_comment_is_saved_and_thanked(): void
    {
        $review = $this->prompt();

        $rated = $this->reply('5');
        $this->assertSame(['RATING-5'], $rated->codes);
        $this->assertStringContainsString('(⭐⭐⭐⭐⭐)', $rated->text);
        $this->assertStringContainsString('ulasan atau saran singkat', $rated->text);
        $this->assertSame(BotReview::RATED, $review->fresh()->status);
        $this->assertSame(5, $review->fresh()->rating);
        $this->assertNotNull($review->fresh()->rated_at);

        $thanks = $this->reply('Bot sangat membantu,   jawabannya cepat!');
        $this->assertSame(['RATING-KOMENTAR'], $thanks->codes);
        $this->assertSame(BotScript::reviewThanks(), $thanks->text);

        $review->refresh();
        $this->assertSame(BotReview::DONE, $review->status);
        $this->assertSame('Bot sangat membantu, jawabannya cepat!', $review->comment, 'Whitespace is collapsed.');
        $this->assertNotNull($review->completed_at);

        // The review exchange starts a fresh session: 0 goes to the main menu.
        $this->assertSame(['M-00'], $this->reply('0')->codes);
    }

    public function test_star_emoji_rating_is_accepted(): void
    {
        $review = $this->prompt();

        $this->assertSame(['RATING-3'], $this->reply('⭐⭐⭐')->codes);
        $this->assertSame(3, $review->fresh()->rating);
    }

    public function test_zero_after_rating_finishes_without_comment(): void
    {
        $review = $this->prompt();
        $this->reply('4');

        $reply = $this->reply('0');

        $this->assertSame(['RATING-SELESAI'], $reply->codes);
        $this->assertSame(BotReview::DONE, $review->fresh()->status);
        $this->assertSame(4, $review->fresh()->rating);
        $this->assertNull($review->fresh()->comment);
    }

    public function test_long_comment_is_truncated(): void
    {
        config(['kancil.review.comment_max_length' => 50]);
        $review = $this->prompt();
        $this->reply('3');

        $this->reply(str_repeat('panjang ', 40));

        $this->assertSame(50, mb_strlen($review->fresh()->comment));
    }

    public function test_menu_number_after_rating_is_not_a_comment_and_is_routed_normally(): void
    {
        $review = $this->prompt();
        $this->reply('Halo');
        // Prompt was ignored by "Halo"; create a fresh one already rated.
        $review = $this->prompt(['status' => BotReview::RATED, 'rating' => 4, 'rated_at' => now()]);

        $reply = $this->reply('1');

        $this->assertSame(BotReview::DONE, $review->fresh()->status);
        $this->assertNull($review->fresh()->comment);
        $this->assertSame(4, $review->fresh()->rating);
        $this->assertNotContains('RATING-KOMENTAR', $reply->codes);
    }

    public function test_greeting_after_rating_is_not_a_comment(): void
    {
        $review = $this->prompt(['status' => BotReview::RATED, 'rating' => 2, 'rated_at' => now()]);

        $reply = $this->reply('Halo');

        $this->assertSame(['M-00'], $reply->codes);
        $this->assertNull($review->fresh()->comment);
        $this->assertSame(BotReview::DONE, $review->fresh()->status);
    }

    public function test_media_after_rating_finishes_without_comment(): void
    {
        $review = $this->prompt(['status' => BotReview::RATED, 'rating' => 5, 'rated_at' => now()]);

        $this->say('', 'image');

        $this->assertSame(BotReview::DONE, $review->fresh()->status);
        $this->assertNull($review->fresh()->comment);
    }

    // ------------------------------------------------------------ skip / ignore / expiry

    public function test_zero_skips_and_shows_main_menu(): void
    {
        $review = $this->prompt();

        $reply = $this->reply('0');

        $this->assertSame(['RATING-LEWATI', 'M-00'], $reply->codes);
        $this->assertStringStartsWith(BotScript::reviewSkipped(), $reply->text);
        $this->assertSame(BotReview::SKIPPED, $review->fresh()->status);
        $this->assertNull($review->fresh()->rating);
    }

    public function test_lewati_word_skips(): void
    {
        $review = $this->prompt();

        $this->assertContains('RATING-LEWATI', $this->reply('Lewati')->codes);
        $this->assertSame(BotReview::SKIPPED, $review->fresh()->status);
    }

    public function test_other_message_ignores_prompt_and_is_handled_normally(): void
    {
        $review = $this->prompt();

        $reply = $this->reply('Halo');

        $this->assertSame(['M-00'], $reply->codes);
        $this->assertSame(BotReview::IGNORED, $review->fresh()->status);

        // The next "5" is a normal menu input again, not a rating.
        $this->assertNotContains('RATING-5', $this->reply('5')->codes);
        $this->assertNull($review->fresh()->rating);
    }

    public function test_out_of_range_number_ignores_prompt(): void
    {
        $review = $this->prompt();

        $this->reply('7');

        $this->assertSame(BotReview::IGNORED, $review->fresh()->status);
    }

    public function test_88_ignores_prompt_and_still_reaches_officer_queue(): void
    {
        $review = $this->prompt();
        $this->reply('Halo');
        $review = $this->prompt();

        $reply = $this->reply('88');

        $this->assertSame(BotReview::IGNORED, $review->fresh()->status);
        $this->assertContains('LYN', $reply->codes);
        $this->assertSame(1, ServiceTicket::count());
    }

    public function test_media_ignores_rating_prompt(): void
    {
        $review = $this->prompt();
        $this->reply('Halo');
        $review = $this->prompt();

        $reply = $this->reply('', 'image');

        $this->assertContains('MSG-04', $reply->codes);
        $this->assertSame(BotReview::IGNORED, $review->fresh()->status);
    }

    public function test_complaint_number_during_prompt_still_checks_complaint_status(): void
    {
        $review = $this->prompt();

        $reply = $this->reply('ADU-202611-0001');

        $this->assertContains('PGD-10', $reply->codes);
        $this->assertSame(BotReview::IGNORED, $review->fresh()->status);
    }

    public function test_input_during_a_form_goes_to_the_form_not_to_the_prompt(): void
    {
        $this->complaintFlow(['1', 'Budi']);
        $review = $this->prompt();

        $reply = $this->reply('3');

        $this->assertSame(['PGD-04'], $reply->codes, 'Complaint category 3 selected.');
        $this->assertSame(BotReview::IGNORED, $review->fresh()->status);
        $this->assertNull($review->fresh()->rating);
        $this->assertSame('3', $this->chat->fresh()->session_state['complaint']['category']);
    }

    public function test_served_flag_is_kept_when_returning_to_main_menu_in_same_session(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $this->reply('0');

        $this->assertTrue($this->chat->fresh()->session_state['served']);
    }

    public function test_expired_prompt_is_no_longer_answered(): void
    {
        $review = $this->prompt(['expires_at' => now()->subMinute()]);

        $reply = $this->reply('5');

        $this->assertNotContains('RATING-5', $reply->codes);
        $this->assertNull($review->fresh()->rating);
        $this->assertSame(BotReview::WAITING, $review->fresh()->status, 'Closed later by kancil:pemeliharaan.');
    }

    public function test_prompt_of_another_conversation_is_not_answered_here(): void
    {
        $other = $this->startChat(['wa_chat_id' => '628999@s.whatsapp.net', 'whatsapp_number' => '628999']);
        $review = BotReview::create([
            'conversation_id' => $other->id, 'whatsapp_number' => '628999', 'trigger' => 'session',
            'status' => BotReview::WAITING, 'prompted_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        $this->startChat();

        $this->reply('Halo');
        $this->reply('5');

        $this->assertNull($review->fresh()->rating);
    }

    public function test_rating_answer_after_expired_session_does_not_send_session_ended_message(): void
    {
        $this->reply('Halo');
        $this->reply('1');
        $this->reply('2');
        $review = $this->prompt();

        Carbon::setTestNow(now()->addHours(2));
        $reply = $this->reply('5');

        $this->assertSame(['RATING-5'], $reply->codes, 'Answer to the prompt wins over the expired-session greeting (MSG-06).');
        $this->assertSame(5, $review->fresh()->rating);
    }
}

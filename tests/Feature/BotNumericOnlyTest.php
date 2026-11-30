<?php

namespace Tests\Feature;

use App\Models\EscalationLog;
use App\Models\LlmLog;
use App\Services\Bot\BotScript;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BotHelpers;
use Tests\TestCase;

/**
 * Kebijakan Imigrasi (30 Nov): selama mode bot hanya angka menu yang dijawab.
 * Teks bebas tidak dijawab AI, walau AI aktif; bot membalas MSG-01/02, lalu MSG-03 + log A1 setelah 3 kali.
 */
class BotNumericOnlyTest extends TestCase
{
    use BotHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atOfficeHours();
        $this->configureIntegration('laravel', llm: true);
        config(['kancil.bot_numeric_only' => true]);
        $this->seedFaqs();
        $this->fakeApis($this->aiJson('Jawaban AI yang tidak boleh muncul.', ['psp-001']));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function assertAiNeverCalled(): void
    {
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'sumopod'));
        $this->assertSame(0, LlmLog::count());
    }

    public function test_free_text_mid_session_gets_msg01_not_ai(): void
    {
        $this->reply('Halo');

        $reply = $this->reply('apa syarat bikin paspor baru?');

        $this->assertSame('MSG-01', $reply->codes[0]);
        $this->assertSame('bot', $reply->sender);
        $this->assertStringContainsString(BotScript::msg('MSG-01'), $reply->text);
        $this->assertStringNotContainsString('Jawaban AI', $reply->text);
        $this->assertAiNeverCalled();
    }

    public function test_question_as_first_message_shows_main_menu_not_ai(): void
    {
        $reply = $this->reply('apa syarat bikin paspor baru?');

        $this->assertSame(['M-00'], $reply->codes);
        $this->assertAiNeverCalled();
    }

    public function test_second_then_third_invalid_text_gets_msg02_then_msg03_and_logs_a1(): void
    {
        $this->reply('Halo');

        $this->assertSame('MSG-01', $this->reply('bagaimana perpanjang paspor yang hilang')->codes[0]);
        $this->assertSame('MSG-02', $this->reply('tolong jelaskan lagi dong')->codes[0]);

        $third = $this->reply('kenapa lama sekali prosesnya');

        $this->assertSame(['MSG-03'], $third->codes);
        $this->assertStringContainsString('*88*', $third->text);
        $this->assertSame(['A1'], EscalationLog::pluck('escalation_code')->all());
        $this->assertAiNeverCalled();
    }

    public function test_free_text_after_an_answer_is_not_answered_by_ai(): void
    {
        $this->reply('Halo');
        $this->reply('1');

        $reply = $this->reply('apakah bisa lewat online saja?');

        $this->assertSame('MSG-01', $reply->codes[0]);
        $this->assertAiNeverCalled();
    }

    public function test_numbers_greeting_and_menu_keyword_still_work(): void
    {
        $this->reply('Halo');

        $this->assertSame('M-01', $this->reply('1')->codes[0]);
        $this->assertSame(['M-00'], $this->reply('0')->codes);
        $this->assertSame(['M-00'], $this->reply('menu')->codes);
        $this->assertSame(['M-00'], $this->reply('selamat pagi')->codes);
        $this->assertAiNeverCalled();
    }

    public function test_flag_off_brings_ai_back(): void
    {
        config(['kancil.bot_numeric_only' => false]);
        $this->reply('Halo');

        $reply = $this->reply('apa syarat bikin paspor baru?');

        $this->assertSame('AI', $reply->codes[0]);
    }
}

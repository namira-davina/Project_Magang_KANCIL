<?php

namespace Tests\Unit;

use App\Services\Bot\BotScript;
use App\Services\Reviews\BotReviewService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pure logic of the bot rating feature: rating parsing, "served session" detection, and prompt texts.
 */
class BotReviewParsingTest extends TestCase
{
    public static function validRatings(): array
    {
        return [
            'plain 5' => ['5', 5],
            'plain 1' => ['1', 1],
            'whatsapp bold' => ['*4*', 4],
            'trailing dot' => ['3.', 3],
            'surrounding spaces' => ['  2  ', 2],
            'nilai prefix' => ['nilai 4', 4],
            'rating prefix' => ['Rating 5', 5],
            'bintang suffix' => ['4 bintang', 4],
            'slash five' => ['3/5', 3],
            'dari lima' => ['5 dari 5', 5],
            'one star emoji' => ['⭐', 1],
            'five star emoji' => ['⭐⭐⭐⭐⭐', 5],
            'stars with spaces' => ['⭐ ⭐ ⭐', 3],
            'glowing stars' => ['🌟🌟', 2],
        ];
    }

    #[DataProvider('validRatings')]
    public function test_parses_valid_ratings(string $input, int $expected): void
    {
        $this->assertSame($expected, BotReviewService::parseRating($input));
    }

    public static function invalidRatings(): array
    {
        return [
            'zero (skip)' => ['0'],
            'six' => ['6'],
            'two digits' => ['45'],
            'menu shortcut 88' => ['88'],
            'negative' => ['-3'],
            'decimal' => ['4.5'],
            'word' => ['bagus'],
            'greeting' => ['halo'],
            'empty' => [''],
            'six stars' => ['⭐⭐⭐⭐⭐⭐'],
            'number inside sentence' => ['saya kasih 5 karena cepat'],
        ];
    }

    #[DataProvider('invalidRatings')]
    public function test_rejects_invalid_ratings(string $input): void
    {
        $this->assertNull(BotReviewService::parseRating($input));
    }

    public function test_served_session_requires_served_flag_without_open_complaint_draft_or_queue(): void
    {
        $this->assertTrue(BotReviewService::servedInSession(['served' => true, 'pgd' => null, 'queued' => false]));
        $this->assertFalse(BotReviewService::servedInSession([]));
        $this->assertFalse(BotReviewService::servedInSession(['served' => false]));
        $this->assertFalse(BotReviewService::servedInSession(['served' => 'yes']));
        $this->assertFalse(BotReviewService::servedInSession(['served' => true, 'pgd' => 'PGD-04']));
        $this->assertFalse(BotReviewService::servedInSession(['served' => true, 'queued' => true]));
    }

    public function test_prompt_texts_are_optional_and_explain_the_scale(): void
    {
        $prompt = BotScript::reviewPrompt();

        $this->assertStringContainsString('*1* sampai *5*', $prompt);
        $this->assertStringContainsString('opsional', $prompt);
        $this->assertStringContainsString('Ketik *0* untuk melewati', $prompt);

        $this->assertStringContainsString('⭐⭐⭐⭐)', BotScript::reviewAskComment(4));
        $this->assertStringContainsString('(⭐)', BotScript::reviewAskComment(0), 'Clamped to at least one star.');
        $this->assertStringContainsString('(⭐⭐⭐⭐⭐)', BotScript::reviewAskComment(9), 'Clamped to five stars.');
        $this->assertStringContainsString(BotScript::MAIN_MENU_FOOTER, BotScript::reviewThanks());
    }
}

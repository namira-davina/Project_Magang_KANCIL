<?php

namespace Tests\Feature;

use App\Models\BotReview;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Reviews\BotReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesData;
use Tests\TestCase;

/**
 * "Ulasan Bot" management page (list, filters, statistics, settings, delete), role access,
 * and the review summary card on the main dashboard.
 */
class UlasanPageTest extends TestCase
{
    use CreatesData, RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['kancil.bot_engine' => 'laravel']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role): User
    {
        return $this->makeUser(['role' => $role, 'username' => $role, 'email' => "{$role}@example.com", 'name' => ucfirst($role)]);
    }

    private function review(array $overrides = [], string $name = 'Budi'): BotReview
    {
        $this->seq++;
        $conversation = Conversation::create([
            'wa_chat_id' => "62811000{$this->seq}@s.whatsapp.net",
            'whatsapp_number' => "62811000{$this->seq}",
            'user_name' => $name,
            'channel' => 'whatsapp',
            'started_at' => now(),
        ]);

        $rating = array_key_exists('rating', $overrides) ? $overrides['rating'] : 5;

        return BotReview::create(array_merge([
            'conversation_id' => $conversation->id,
            'whatsapp_number' => $conversation->whatsapp_number,
            'trigger' => BotReview::TRIGGER_SESSION,
            'status' => $rating ? BotReview::DONE : BotReview::IGNORED,
            'rating' => $rating,
            'prompted_at' => now(),
            'expires_at' => now()->addDay(),
            'rated_at' => $rating ? now() : null,
        ], $overrides));
    }

    // ------------------------------------------------------------ access

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('ulasan'))->assertRedirect(route('login'));
        $this->put(route('ulasan.pengaturan'))->assertRedirect(route('login'));
    }

    /** @return array<string, array{string, int, bool}> */
    public static function roles(): array
    {
        return [
            'admin' => ['admin', 200, true],
            'pimpinan' => ['pimpinan', 200, false],
            'petugas' => ['petugas', 403, false],
        ];
    }

    #[DataProvider('roles')]
    public function test_page_access_per_role(string $role, int $status, bool $canManage): void
    {
        $this->actingAs($this->user($role));
        $review = $this->review(['comment' => 'Bagus']);

        $response = $this->get(route('ulasan'))->assertStatus($status);

        if ($status === 200) {
            $response->assertSee('Ulasan Bot')->assertSee('Bagus');
            $canManage
                ? $response->assertSee('Simpan Pengaturan')->assertSee(route('ulasan.destroy', $review))
                : $response->assertDontSee('Simpan Pengaturan')->assertDontSee(route('ulasan.destroy', $review));
        }

        $this->put(route('ulasan.pengaturan'), ['enabled' => 1, 'every_sessions' => 4, 'window_hours' => 12])
            ->assertStatus($canManage ? 302 : 403);
        $this->delete(route('ulasan.destroy', $review))->assertStatus($canManage ? 302 : 403);
    }

    #[DataProvider('roles')]
    public function test_sidebar_link_only_for_admin_and_pimpinan(string $role, int $status): void
    {
        $this->actingAs($this->user($role));

        $response = $this->get(route('admin.dashboard'))->assertOk();
        $status === 200 ? $response->assertSee('Ulasan Bot') : $response->assertDontSee('Ulasan Bot');
    }

    // ------------------------------------------------------------ list & filters

    public function test_default_list_shows_only_rated_reviews_newest_first(): void
    {
        $this->actingAs($this->user('admin'));
        $this->review(['comment' => 'Komentar lama', 'prompted_at' => now()->subDays(2)]);
        $this->review(['comment' => 'Komentar baru']);
        $this->review(['rating' => null, 'comment' => null, 'status' => BotReview::WAITING]);

        $response = $this->get(route('ulasan'))->assertOk();

        $this->assertSame(2, $response->viewData('reviews')->total());
        $response->assertSeeInOrder(['Komentar baru', 'Komentar lama']);
    }

    public function test_status_all_includes_unanswered_prompts(): void
    {
        $this->actingAs($this->user('admin'));
        $this->review();
        $this->review(['rating' => null, 'status' => BotReview::IGNORED]);
        $this->review(['rating' => null, 'status' => BotReview::SKIPPED]);

        $this->assertSame(3, $this->get(route('ulasan', ['status' => 'semua']))->viewData('reviews')->total());
        $this->assertSame(1, $this->get(route('ulasan', ['status' => BotReview::SKIPPED]))->viewData('reviews')->total());
    }

    public function test_filter_by_rating_search_and_date(): void
    {
        $this->actingAs($this->user('admin'));
        $this->review(['rating' => 5, 'comment' => 'Cepat sekali']);
        $this->review(['rating' => 2, 'comment' => 'Kurang jelas'], 'Siti Aminah');
        $this->review(['rating' => 2, 'comment' => 'Lama', 'prompted_at' => Carbon::parse('2026-01-15 10:00')]);

        $this->assertSame(2, $this->get(route('ulasan', ['rating' => 2]))->viewData('reviews')->total());
        $this->assertSame(1, $this->get(route('ulasan', ['q' => 'cepat']))->viewData('reviews')->total());
        $this->assertSame(1, $this->get(route('ulasan', ['q' => 'Siti']))->viewData('reviews')->total(), 'Search by applicant name.');
        $this->assertSame(1, $this->get(route('ulasan', ['q' => '628110002']))->viewData('reviews')->total(), 'Search by number.');
        $this->assertSame(0, $this->get(route('ulasan', ['q' => '%']))->viewData('reviews')->total(), 'LIKE wildcards are escaped.');

        $january = $this->get(route('ulasan', ['dari' => '2026-01-01', 'sampai' => '2026-01-31']));
        $this->assertSame(1, $january->viewData('reviews')->total());
        $this->assertSame(1, $january->viewData('summary')['rated'], 'Statistics follow the date filter.');
    }

    public function test_end_date_only_filter_is_valid(): void
    {
        $this->actingAs($this->user('admin'));
        $this->review(['prompted_at' => Carbon::parse('2026-01-15 10:00')]);
        $this->review();

        $response = $this->get(route('ulasan', ['sampai' => '2026-01-31']))->assertOk()->assertSessionHasNoErrors();

        $this->assertSame(1, $response->viewData('reviews')->total());
    }

    public function test_response_rate_leaves_out_prompts_still_open(): void
    {
        $this->review(['rating' => 5]);
        $this->review(['rating' => null, 'status' => BotReview::IGNORED]);
        $this->review(['rating' => null, 'status' => BotReview::WAITING, 'expires_at' => now()->addHours(5)]);
        $this->review(['rating' => null, 'status' => BotReview::WAITING, 'expires_at' => now()->subMinute()]);

        $summary = app(BotReviewService::class)->summary();

        $this->assertSame(4, $summary['prompted']);
        $this->assertSame(33.3, $summary['response_rate'], '1 rated of 3 closed prompts.');
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->actingAs($this->user('admin'));

        $this->get(route('ulasan', ['rating' => 9]))->assertSessionHasErrors('rating');
        $this->get(route('ulasan', ['status' => 'hapus']))->assertSessionHasErrors('status');
        $this->get(route('ulasan', ['dari' => '2026-02-01', 'sampai' => '2026-01-01']))->assertSessionHasErrors('sampai');
        $this->get(route('ulasan', ['dari' => '01/02/2026']))->assertSessionHasErrors('dari');
    }

    public function test_list_is_paginated_and_keeps_filters(): void
    {
        $this->actingAs($this->user('admin'));

        foreach (range(1, 17) as $i) {
            $this->review(['rating' => 4]);
        }

        $first = $this->get(route('ulasan', ['rating' => 4]))->assertOk();
        $this->assertCount(15, $first->viewData('reviews')->items());
        $first->assertSee('Halaman 1 dari 2')->assertSee('rating=4&amp;page=2', false);

        $this->assertCount(2, $this->get(route('ulasan', ['rating' => 4, 'page' => 2]))->viewData('reviews')->items());
    }

    public function test_comment_is_escaped(): void
    {
        $this->actingAs($this->user('admin'));
        $this->review(['comment' => '<script>alert(1)</script>']);

        $this->get(route('ulasan'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_statistics(): void
    {
        $this->actingAs($this->user('pimpinan'));
        $this->review(['rating' => 5, 'comment' => 'Mantap']);
        $this->review(['rating' => 4]);
        $this->review(['rating' => 1, 'comment' => 'Buruk']);
        $this->review(['rating' => null, 'status' => BotReview::IGNORED]);

        $summary = $this->get(route('ulasan'))->assertOk()->viewData('summary');

        $this->assertSame(3.3, $summary['average']);
        $this->assertSame(3, $summary['rated']);
        $this->assertSame(2, $summary['comments']);
        $this->assertSame(4, $summary['prompted']);
        $this->assertSame(75.0, $summary['response_rate']);
        $this->assertSame(66.7, $summary['satisfied_rate']);
        $this->assertSame([5 => 1, 4 => 1, 3 => 0, 2 => 0, 1 => 1], $summary['distribution']);
    }

    public function test_empty_statistics(): void
    {
        $summary = app(BotReviewService::class)->summary();

        $this->assertNull($summary['average']);
        $this->assertNull($summary['response_rate']);
        $this->assertNull($summary['satisfied_rate']);
        $this->assertSame(0, $summary['rated']);
    }

    // ------------------------------------------------------------ settings

    public function test_defaults_come_from_config_until_saved(): void
    {
        config(['kancil.review.every_sessions' => 4, 'kancil.review.window_hours' => 12, 'kancil.review.enabled' => false]);

        $this->assertSame(['enabled' => false, 'every_sessions' => 4, 'window_hours' => 12], app(BotReviewService::class)->settings());
    }

    public function test_out_of_range_stored_settings_are_clamped(): void
    {
        BotSetting::create(['setting_key' => 'review_every_sessions', 'setting_value' => '0']);
        BotSetting::create(['setting_key' => 'review_window_hours', 'setting_value' => '99']);

        $settings = app(BotReviewService::class)->settings();
        $this->assertSame(1, $settings['every_sessions']);
        $this->assertSame(24, $settings['window_hours']);
    }

    public function test_admin_saves_settings(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin);

        $this->put(route('ulasan.pengaturan'), ['enabled' => '0', 'every_sessions' => 4, 'window_hours' => 6])
            ->assertRedirect(route('ulasan'))
            ->assertSessionHas('success');

        $this->assertSame(['enabled' => false, 'every_sessions' => 4, 'window_hours' => 6], app(BotReviewService::class)->settings());
        $this->assertSame($admin->id, BotSetting::where('setting_key', 'review_every_sessions')->value('updated_by'));
        $this->assertFalse(app(BotReviewService::class)->active());

        // Unchecked checkbox (only the hidden "0") keeps it disabled; checked enables it again.
        $this->put(route('ulasan.pengaturan'), ['enabled' => '1', 'every_sessions' => 3, 'window_hours' => 24]);
        $this->assertTrue(app(BotReviewService::class)->settings()['enabled']);

        $this->get(route('ulasan'))->assertSee('value="3"', false)->assertSee('Aktif');
    }

    public function test_settings_validation(): void
    {
        $this->actingAs($this->user('admin'));

        $this->put(route('ulasan.pengaturan'), ['every_sessions' => 0, 'window_hours' => 25])
            ->assertSessionHasErrors(['every_sessions', 'window_hours']);
        $this->put(route('ulasan.pengaturan'), ['every_sessions' => 21, 'window_hours' => 0])
            ->assertSessionHasErrors(['every_sessions', 'window_hours']);
        $this->put(route('ulasan.pengaturan'), ['every_sessions' => 'abc', 'window_hours' => ''])
            ->assertSessionHasErrors(['every_sessions', 'window_hours']);

        $this->assertSame(0, BotSetting::count());
    }

    public function test_warning_when_bot_engine_is_balesotomatis(): void
    {
        config(['kancil.bot_engine' => 'balesotomatis']);
        $this->actingAs($this->user('admin'));

        $this->get(route('ulasan'))->assertSee('BOT_ENGINE=laravel');
    }

    // ------------------------------------------------------------ delete

    public function test_admin_deletes_review(): void
    {
        $this->actingAs($this->user('admin'));
        $review = $this->review(['comment' => 'spam spam']);

        $this->from(route('ulasan'))->delete(route('ulasan.destroy', $review))
            ->assertRedirect(route('ulasan'))
            ->assertSessionHas('success', 'Ulasan dihapus.');

        $this->assertModelMissing($review);
        $this->assertNotNull(Conversation::find($review->conversation_id), 'Conversation is kept.');
    }

    public function test_delete_unknown_review_is_404(): void
    {
        $this->actingAs($this->user('admin'));

        $this->delete('/ulasan/999')->assertNotFound();
    }

    // ------------------------------------------------------------ dashboard card

    public function test_dashboard_shows_review_summary_and_latest_comments(): void
    {
        $this->actingAs($this->user('admin'));
        $this->review(['rating' => 5, 'comment' => 'Sangat membantu', 'rated_at' => now()->subMinutes(3)]);
        $this->review(['rating' => 4, 'comment' => 'Cukup cepat', 'rated_at' => now()->subMinutes(2)]);
        $this->review(['rating' => 3, 'comment' => 'Lumayan', 'rated_at' => now()->subMinute()]);
        $this->review(['rating' => 4, 'comment' => 'Paling baru']);
        $this->review(['rating' => 2]);

        $response = $this->get(route('admin.dashboard'))->assertOk();

        $response->assertSee('Ulasan Pengguna Bot')
            ->assertSee('3,6')
            ->assertSee('5 ulasan')
            ->assertSee('Lihat Semua Ulasan')
            ->assertSee(route('ulasan'))
            ->assertSeeInOrder(['Paling baru', 'Lumayan', 'Cukup cepat'])
            ->assertDontSee('Sangat membantu');
    }

    public function test_dashboard_card_without_link_for_petugas_and_empty_state(): void
    {
        $this->actingAs($this->user('petugas'));

        $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Ulasan Pengguna Bot')
            ->assertSee('Belum ada ulasan tertulis.')
            ->assertDontSee('Lihat Semua Ulasan');
    }

    public function test_dashboard_card_mentions_disabled_prompt(): void
    {
        BotSetting::create(['setting_key' => 'review_enabled', 'setting_value' => '0']);
        $this->actingAs($this->user('pimpinan'));

        $this->get(route('admin.dashboard'))->assertOk()->assertSee('ajakan sedang nonaktif');
    }
}

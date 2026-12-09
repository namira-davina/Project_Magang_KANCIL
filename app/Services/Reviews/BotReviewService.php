<?php

namespace App\Services\Reviews;

use App\Models\BotReview;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Bot\BotScript;
use App\Services\Whatsapp\WhatsappMessenger;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Optional bot rating/review (1-5 + optional comment), asked after a session ends:
 *  - ticket : an officer resolved the applicant's service ticket (closing message sent);
 *  - session: a bot session that actually served the applicant (answer shown, complaint sent, ...) went idle
 *             for kancil.session_timeout_minutes (detected by kancil:pemeliharaan).
 *
 * Anti-spam: every ended session increments conversations.review_sessions and the prompt is sent only on every
 * N-th session (default 3). Numbers that already gave a rating are never asked again; at most one prompt is pending
 * per conversation; the prompt expires after window_hours. Opsi A (BalesOtomatis AI replies) never asks.
 */
class BotReviewService
{
    public const SETTING_KEYS = [
        'enabled' => 'review_enabled',
        'every_sessions' => 'review_every_sessions',
        'window_hours' => 'review_window_hours',
    ];

    public const MAX_EVERY_SESSIONS = 20;

    public const MAX_WINDOW_HOURS = 24;

    // Outcomes of BotReviewService::answer().
    public const OUTCOME_RATED = 'rated';

    public const OUTCOME_COMMENTED = 'commented';

    public const OUTCOME_COMMENT_SKIPPED = 'comment_skipped';

    public const OUTCOME_SKIPPED = 'skipped';

    /** The message is not an answer to the prompt: prompt closed, the bot handles the message as usual. */
    public const OUTCOME_PASS = 'pass';

    private const SKIP_WORDS = ['0', 'lewati', 'lewat', 'skip', 'tidak', 'nanti', 'gak', 'ga', 'tdk', 'no'];

    private const NOT_A_COMMENT = ['menu', 'batal', '88', '99'];

    public function __construct(private readonly WhatsappMessenger $messenger) {}

    // ---------------------------------------------------------------- settings

    /** @return array{enabled: bool, every_sessions: int, window_hours: int} */
    public function settings(): array
    {
        $stored = BotSetting::whereIn('setting_key', array_values(self::SETTING_KEYS))->pluck('setting_value', 'setting_key');
        $value = fn (string $key, $default) => $stored->has(self::SETTING_KEYS[$key]) && $stored[self::SETTING_KEYS[$key]] !== null
            ? $stored[self::SETTING_KEYS[$key]]
            : $default;

        return [
            'enabled' => filter_var($value('enabled', config('kancil.review.enabled', true)), FILTER_VALIDATE_BOOLEAN),
            'every_sessions' => self::clamp((int) $value('every_sessions', config('kancil.review.every_sessions', 3)), 1, self::MAX_EVERY_SESSIONS),
            'window_hours' => self::clamp((int) $value('window_hours', config('kancil.review.window_hours', 24)), 1, self::MAX_WINDOW_HOURS),
        ];
    }

    /** @param array{enabled: bool, every_sessions: int, window_hours: int} $values */
    public function saveSettings(array $values, ?User $user = null): void
    {
        $descriptions = [
            'enabled' => 'Ajakan rating & ulasan bot aktif (1/0)',
            'every_sessions' => 'Ajakan rating muncul tiap N sesi berakhir per nomor WhatsApp',
            'window_hours' => 'Batas waktu menjawab ajakan rating (jam)',
        ];

        foreach (self::SETTING_KEYS as $field => $key) {
            $stored = $field === 'enabled' ? ($values[$field] ? '1' : '0') : (string) (int) $values[$field];

            BotSetting::updateOrCreate(['setting_key' => $key], [
                'setting_value' => $stored,
                'description' => $descriptions[$field],
                'updated_by' => $user?->id,
            ]);
        }
    }

    /** The feature runs only with BOT_ENGINE=laravel (Opsi B) and when enabled from the dashboard. */
    public function active(): bool
    {
        return config('kancil.bot_engine') === 'laravel' && $this->settings()['enabled'];
    }

    // ---------------------------------------------------------------- session end

    /**
     * Count one ended session for the conversation and send the rating prompt when it is due.
     * $endedAt marks the counted session (default now); messages after it belong to a new session. For idle sessions it is
     * the session's last inbound time: when a new message arrived meanwhile, nothing is counted (the session continues).
     * No prompt while the applicant is in the middle of a form (complaint draft, passport status lookup).
     * Returns the prompt created, or null when no prompt was sent.
     */
    public function sessionEnded(Conversation $conversation, string $trigger, ?ServiceTicket $ticket = null, ?CarbonInterface $endedAt = null): ?BotReview
    {
        if (! $this->active()) {
            return null;
        }

        $settings = $this->settings();

        $review = DB::transaction(function () use ($conversation, $trigger, $ticket, $settings, $endedAt) {
            $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->first();

            if (! $locked || ($endedAt && ! $locked->last_inbound_at?->equalTo($endedAt))) {
                return null;
            }

            $sessions = (int) $locked->review_sessions + 1;
            $locked->forceFill(['review_sessions' => $sessions, 'review_counted_at' => $endedAt ?? now()])->save();
            $conversation->forceFill(['review_sessions' => $sessions, 'review_counted_at' => $locked->review_counted_at]);

            if ($sessions % $settings['every_sessions'] !== 0 || self::inForm($locked->session_state ?? [])
                || $this->hasRated($locked) || $this->pendingFor($locked)) {
                return null;
            }

            return BotReview::create([
                'conversation_id' => $locked->id,
                'whatsapp_number' => $locked->whatsapp_number,
                'service_ticket_id' => $ticket?->id,
                'trigger' => $trigger,
                'status' => BotReview::WAITING,
                'session_no' => $sessions,
                'prompted_at' => now(),
                'expires_at' => now()->addHours($settings['window_hours']),
            ]);
        });

        if ($review) {
            $this->messenger->queue($conversation, BotScript::reviewPrompt(), 'bot',
                meta: ['codes' => ['RATING-ASK'], 'review_id' => $review->id]);
        }

        return $review;
    }

    /**
     * Served bot sessions that went idle (>= session timeout, within idle_max_hours) are counted once.
     * Sessions where the bot served nothing (e.g. only "Halo") are marked as processed without counting.
     *
     * @return int sessions counted
     */
    public function closeIdleSessions(): int
    {
        if (! $this->active()) {
            return 0;
        }

        $timeout = max(1, (int) config('kancil.session_timeout_minutes', 30));
        $maxHours = max(1, (int) config('kancil.review.idle_max_hours', 3));
        $counted = 0;

        Conversation::where('conversation_mode', Conversation::MODE_BOT)
            ->whereNotNull('last_inbound_at')
            ->where('last_inbound_at', '<=', now()->subMinutes($timeout))
            ->where('last_inbound_at', '>=', now()->subHours($maxHours))
            ->where(fn (Builder $q) => $q->whereNull('review_counted_at')->orWhereColumn('review_counted_at', '<', 'last_inbound_at'))
            // eachById: processed rows leave the result set, so offset paging would skip rows.
            ->eachById(function (Conversation $conversation) use (&$counted) {
                if (! self::servedInSession($conversation->session_state ?? [])) {
                    $conversation->forceFill(['review_counted_at' => $conversation->last_inbound_at])->save();

                    return;
                }

                $before = (int) $conversation->review_sessions;
                $this->sessionEnded($conversation, BotReview::TRIGGER_SESSION, endedAt: $conversation->last_inbound_at);
                $counted += (int) $conversation->review_sessions > $before ? 1 : 0;
            });

        return $counted;
    }

    /** The bot served the applicant in this session and no complaint draft was abandoned halfway. */
    public static function servedInSession(array $state): bool
    {
        return ($state['served'] ?? false) === true && empty($state['pgd']) && empty($state['queued']);
    }

    /** Applicant is filling in a form whose input must not be read as a rating. */
    public static function inForm(array $state): bool
    {
        return ! empty($state['pgd']) || ($state['status'] ?? false) === true;
    }

    /** Close a pending prompt as ignored (the applicant moved on). */
    public function dismiss(BotReview $review): void
    {
        $review->update([
            'status' => $review->rating === null ? BotReview::IGNORED : BotReview::DONE,
            'completed_at' => now(),
        ]);
    }

    /** Close prompts nobody answered in time. @return int prompts closed */
    public function expireStale(): int
    {
        $ignored = BotReview::where('status', BotReview::WAITING)->where('expires_at', '<=', now())
            ->update(['status' => BotReview::IGNORED, 'completed_at' => now()]);

        $done = BotReview::where('status', BotReview::RATED)->where('expires_at', '<=', now())
            ->update(['status' => BotReview::DONE, 'completed_at' => now()]);

        return $ignored + $done;
    }

    public function pendingFor(Conversation $conversation): ?BotReview
    {
        return BotReview::where('conversation_id', $conversation->id)->pending()->latest('id')->first();
    }

    /** Already rated (same conversation, or the same WhatsApp number in another conversation): never ask again. */
    public function hasRated(Conversation $conversation): bool
    {
        return BotReview::rated()
            ->where(fn (Builder $q) => $q->where('conversation_id', $conversation->id)
                ->when($conversation->whatsapp_number, fn (Builder $q, $number) => $q->orWhere('whatsapp_number', $number)))
            ->exists();
    }

    // ---------------------------------------------------------------- applicant answer

    /**
     * Applicant message while a prompt is pending.
     *  waiting for rating : 1-5 (or ⭐ x N) = rated; 0 / "lewati" = skipped; anything else = pass (prompt ignored)
     *  waiting for comment: 0 / "lewati" = finished without comment; menu numbers, greetings and media = pass
     *                       (finished without comment); other text = comment saved
     *
     * @return array{0: string, 1: BotReview} [outcome, review]
     */
    public function answer(BotReview $review, string $text, bool $isMedia, bool $isGreeting = false): array
    {
        $command = self::command($text);

        if ($review->status === BotReview::WAITING) {
            $rating = $isMedia ? null : self::parseRating($text);

            if ($rating !== null) {
                $review->update(['rating' => $rating, 'status' => BotReview::RATED, 'rated_at' => now()]);

                return [self::OUTCOME_RATED, $review];
            }

            if (! $isMedia && in_array($command, self::SKIP_WORDS, true)) {
                $review->update(['status' => BotReview::SKIPPED, 'completed_at' => now()]);

                return [self::OUTCOME_SKIPPED, $review];
            }

            $review->update(['status' => BotReview::IGNORED, 'completed_at' => now()]);

            return [self::OUTCOME_PASS, $review];
        }

        if (! $isMedia && in_array($command, self::SKIP_WORDS, true)) {
            $review->update(['status' => BotReview::DONE, 'completed_at' => now()]);

            return [self::OUTCOME_COMMENT_SKIPPED, $review];
        }

        $comment = trim(preg_replace('/\s+/u', ' ', $text));

        if ($isMedia || $isGreeting || $comment === '' || ctype_digit($command) || in_array($command, self::NOT_A_COMMENT, true)) {
            $review->update(['status' => BotReview::DONE, 'completed_at' => now()]);

            return [self::OUTCOME_PASS, $review];
        }

        $review->update([
            'comment' => mb_substr($comment, 0, (int) config('kancil.review.comment_max_length', 1000)),
            'status' => BotReview::DONE,
            'completed_at' => now(),
        ]);

        return [self::OUTCOME_COMMENTED, $review];
    }

    /** "5", "*4*", "3.", "nilai 4", "4 bintang", "⭐⭐⭐⭐⭐" => 1-5; anything else (0, 6, "45", text) => null. */
    public static function parseRating(string $text): ?int
    {
        $command = self::command($text);

        if (preg_match('/^(?:nilai|rating|bintang)?\s*([1-5])\s*(?:bintang|stars?|\/\s*5|dari\s*5)?$/u', $command, $m)) {
            return (int) $m[1];
        }

        $stars = preg_replace('/[\x{FE0F}\s]+/u', '', $command);

        if ($stars !== '' && preg_match('/^(?:\x{2B50}|\x{1F31F}){1,5}$/u', $stars)) {
            return mb_strlen($stars);
        }

        return null;
    }

    private static function command(string $text): string
    {
        return trim(mb_strtolower(preg_replace('/^[\s*_~.,!?]+|[\s*_~.,!?]+$/u', '', $text)));
    }

    // ---------------------------------------------------------------- dashboard

    /**
     * Rating statistics for prompts sent in [from, to] (all time when null).
     *
     * response_rate = rated / prompts no longer waiting for a rating (open prompts are left out).
     *
     * @return array{average: float|null, rated: int, comments: int, prompted: int, response_rate: float|null,
     *               satisfied_rate: float|null, distribution: array<int, int>}
     */
    public function summary(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $base = BotReview::query()
            ->when($from, fn (Builder $q) => $q->where('prompted_at', '>=', $from))
            ->when($to, fn (Builder $q) => $q->where('prompted_at', '<=', $to));

        $prompted = (clone $base)->count();
        // Response rate only over prompts that can no longer be answered or were answered (open prompts may still reply).
        $closed = (clone $base)->where(fn (Builder $q) => $q->whereNotIn('status', [BotReview::WAITING])->orWhere('expires_at', '<=', now()))->count();
        $byRating = (clone $base)->rated()->select('rating', DB::raw('COUNT(*) as total'))->groupBy('rating')->pluck('total', 'rating');
        $comments = (clone $base)->rated()->whereNotNull('comment')->count();

        $distribution = [];

        foreach ([5, 4, 3, 2, 1] as $star) {
            $distribution[$star] = (int) ($byRating[$star] ?? 0);
        }

        $rated = array_sum($distribution);
        $sum = array_sum(array_map(fn ($star, $count) => $star * $count, array_keys($distribution), $distribution));

        return [
            'average' => $rated > 0 ? round($sum / $rated, 1) : null,
            'rated' => $rated,
            'comments' => $comments,
            'prompted' => $prompted,
            'response_rate' => $closed > 0 ? round($rated / $closed * 100, 1) : null,
            'satisfied_rate' => $rated > 0 ? round(($distribution[5] + $distribution[4]) / $rated * 100, 1) : null,
            'distribution' => $distribution,
        ];
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}

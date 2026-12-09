<?php

namespace App\Http\Controllers;

use App\Models\BotReview;
use App\Services\Reviews\BotReviewService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * "Ulasan Bot" page: applicant ratings/reviews of the chatbot, statistics, and prompt settings.
 * Admin and Pimpinan can view; only Admin can change settings or delete a review.
 */
class UlasanController extends Controller
{
    public const PER_PAGE = 15;

    /** Status filter: '' = rated reviews only (default), 'semua' = every prompt, or one BotReview status. */
    public const ALL = 'semua';

    public function __construct(private readonly BotReviewService $reviews) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'status' => ['nullable', Rule::in([self::ALL, ...BotReview::STATUSES])],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('dari'), 'after_or_equal:dari')],
            'q' => ['nullable', 'string', 'max:100'],
        ], [
            'sampai.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal awal.',
        ]);

        $from = isset($filters['dari']) ? Carbon::createFromFormat('Y-m-d', $filters['dari'])->startOfDay() : null;
        $to = isset($filters['sampai']) ? Carbon::createFromFormat('Y-m-d', $filters['sampai'])->endOfDay() : null;

        $reviews = $this->filtered($filters, $from, $to)
            ->with(['conversation:id,user_name,whatsapp_number,wa_chat_id', 'ticket:id,ticket_number'])
            ->orderByDesc('prompted_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('ulasan.index', [
            'reviews' => $reviews,
            'summary' => $this->reviews->summary($from, $to),
            'settings' => $this->reviews->settings(),
            'filters' => $filters + ['rating' => null, 'status' => null, 'dari' => null, 'sampai' => null, 'q' => null],
            'statuses' => BotReview::STATUSES,
            'canManage' => $request->user()->hasRole('admin'),
            'engineActive' => config('kancil.bot_engine') === 'laravel',
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'every_sessions' => ['required', 'integer', 'between:1,'.BotReviewService::MAX_EVERY_SESSIONS],
            'window_hours' => ['required', 'integer', 'between:1,'.BotReviewService::MAX_WINDOW_HOURS],
        ], [
            'every_sessions.required' => 'Frekuensi ajakan wajib diisi.',
            'every_sessions.between' => 'Frekuensi ajakan harus 1 sampai '.BotReviewService::MAX_EVERY_SESSIONS.' sesi.',
            'window_hours.required' => 'Batas waktu menjawab wajib diisi.',
            'window_hours.between' => 'Batas waktu menjawab harus 1 sampai '.BotReviewService::MAX_WINDOW_HOURS.' jam.',
        ]);

        $this->reviews->saveSettings([
            'enabled' => $request->boolean('enabled'),
            'every_sessions' => (int) $validated['every_sessions'],
            'window_hours' => (int) $validated['window_hours'],
        ], $request->user());

        return redirect()->route('ulasan')->with('success', 'Pengaturan ulasan bot disimpan.');
    }

    public function destroy(BotReview $review): RedirectResponse
    {
        $review->delete();

        return back()->with('success', 'Ulasan dihapus.');
    }

    private function filtered(array $filters, ?Carbon $from, ?Carbon $to): Builder
    {
        $status = $filters['status'] ?? null;

        return BotReview::query()
            ->when($status === null || $status === '', fn (Builder $q) => $q->rated())
            ->when($status && $status !== self::ALL, fn (Builder $q) => $q->where('status', $status))
            ->when($filters['rating'] ?? null, fn (Builder $q, $rating) => $q->where('rating', (int) $rating))
            ->when($from, fn (Builder $q) => $q->where('prompted_at', '>=', $from))
            ->when($to, fn (Builder $q) => $q->where('prompted_at', '<=', $to))
            ->when(trim((string) ($filters['q'] ?? '')), function (Builder $q, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';

                $q->where(fn (Builder $q) => $q->where('comment', 'like', $like)
                    ->orWhere('whatsapp_number', 'like', $like)
                    ->orWhereHas('conversation', fn (Builder $c) => $c->where('user_name', 'like', $like)));
            });
    }
}

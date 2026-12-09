@extends('layouts.app')

@section('title', 'Ulasan Bot')
@section('breadcrumb', 'Ulasan Bot')

@php
    /**
     * @var \Illuminate\Pagination\LengthAwarePaginator $reviews
     * @var array $summary
     * @var array $settings
     * @var array $filters
     * @var array $statuses
     * @var bool  $canManage
     * @var bool  $engineActive
     */
    $statusClass = fn (string $status) => match ($status) {
        'Selesai', 'Dinilai' => 'success',
        'Menunggu' => 'waiting',
        default => 'bot',
    };
@endphp

@section('content')

    {{-- PAGE HEADER --}}
    <div class="page-heading-action">
        <div>
            <h1>Ulasan Bot</h1>
            <p>Rating dan ulasan pemohon tentang layanan chat KANCIL SAPA. Ajakan bersifat opsional dan tidak ditampilkan lagi kepada nomor yang sudah memberi rating.</p>
        </div>
    </div>

    @if (session('success'))
        <div class="alert-banner success ulasan-alert" data-testid="ulasan-flash">{{ session('success') }}</div>
    @endif

    @if ($errors->any())
        <div class="alert-banner error ulasan-alert ulasan-alert-error" data-testid="ulasan-errors">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @unless ($engineActive)
        <div class="alert-banner ulasan-alert ulasan-alert-warning">
            Ajakan rating hanya dikirim saat bot memakai mesin Laravel (<code>BOT_ENGINE=laravel</code>). Pada mode BalesOtomatis, ajakan tidak dikirim.
        </div>
    @endunless

    {{-- STAT CARDS --}}
    <div class="stat-grid-4" id="ulasanStats">
        <div class="stat-metric-card">
            <div class="stat-metric-header"><span class="stat-metric-label">Rata-rata Rating</span></div>
            <div class="stat-metric-value" id="ulasanRataRata">
                {{ $summary['average'] !== null ? number_format($summary['average'], 1, ',', '.') : '-' }}<span class="rating-scale"> / 5</span>
            </div>
            <div class="stat-metric-footer">
                <span class="rating-stars" aria-hidden="true">@for ($i = 1; $i <= 5; $i++)<span class="{{ $summary['average'] !== null && $i <= round($summary['average']) ? 'is-on' : '' }}">★</span>@endfor</span>
            </div>
        </div>
        <div class="stat-metric-card">
            <div class="stat-metric-header"><span class="stat-metric-label">Total Ulasan</span></div>
            <div class="stat-metric-value" id="ulasanTotal">{{ number_format($summary['rated'], 0, ',', '.') }}</div>
            <div class="stat-metric-footer">{{ number_format($summary['comments'], 0, ',', '.') }} dengan komentar</div>
        </div>
        <div class="stat-metric-card">
            <div class="stat-metric-header"><span class="stat-metric-label">Tingkat Respons</span></div>
            <div class="stat-metric-value" id="ulasanRespons">{{ $summary['response_rate'] !== null ? number_format($summary['response_rate'], 1, ',', '.').'%' : '-' }}</div>
            <div class="stat-metric-footer">dari {{ number_format($summary['prompted'], 0, ',', '.') }} ajakan terkirim</div>
        </div>
        <div class="stat-metric-card">
            <div class="stat-metric-header"><span class="stat-metric-label">Pemohon Puas</span></div>
            <div class="stat-metric-value" id="ulasanPuas">{{ $summary['satisfied_rate'] !== null ? number_format($summary['satisfied_rate'], 1, ',', '.').'%' : '-' }}</div>
            <div class="stat-metric-footer">rating 4 dan 5</div>
        </div>
    </div>

    <div class="ulasan-top-grid">

        {{-- RATING DISTRIBUTION --}}
        <section class="content-panel">
            <div class="panel-heading-row">
                <div>
                    <h3>Distribusi Rating</h3>
                    <p>Jumlah ulasan per nilai bintang</p>
                </div>
            </div>
            @include('ulasan.partials.distribution', ['distribution' => $summary['distribution'], 'total' => $summary['rated']])
        </section>

        {{-- SETTINGS --}}
        <section class="content-panel" id="ulasanPengaturan">
            <div class="panel-heading-row">
                <div>
                    <h3>Pengaturan Ajakan Rating</h3>
                    <p>Ajakan dikirim setelah petugas menyelesaikan tiket, atau setelah sesi bot yang sudah melayani pemohon berakhir ({{ (int) config('kancil.session_timeout_minutes', 30) }} menit tanpa pesan).</p>
                </div>
                <span class="badge-status-pill {{ $settings['enabled'] ? 'success' : 'bot' }}" data-testid="ulasan-status-fitur">{{ $settings['enabled'] ? 'Aktif' : 'Nonaktif' }}</span>
            </div>

            @if ($canManage)
                <form method="POST" action="{{ route('ulasan.pengaturan') }}" class="ulasan-settings-form">
                    @csrf
                    @method('PUT')

                    <label class="ulasan-toggle">
                        <input type="hidden" name="enabled" value="0">
                        <input type="checkbox" name="enabled" value="1" id="ulasanAktif" @checked(old('enabled', $settings['enabled']))>
                        <span>Kirim ajakan rating & ulasan ke pemohon</span>
                    </label>

                    <div class="form-row-2col">
                        <div class="form-group-clean">
                            <label for="ulasanFrekuensi">Muncul tiap berapa sesi berakhir</label>
                            <input type="number" min="1" max="{{ \App\Services\Reviews\BotReviewService::MAX_EVERY_SESSIONS }}" id="ulasanFrekuensi" name="every_sessions" class="form-control-clean" value="{{ old('every_sessions', $settings['every_sessions']) }}" required>
                            <span class="form-helper-note">Contoh 3 = sesi ke-3, ke-6, dst. per nomor WhatsApp.</span>
                        </div>
                        <div class="form-group-clean">
                            <label for="ulasanBatasJam">Batas waktu menjawab (jam)</label>
                            <input type="number" min="1" max="{{ \App\Services\Reviews\BotReviewService::MAX_WINDOW_HOURS }}" id="ulasanBatasJam" name="window_hours" class="form-control-clean" value="{{ old('window_hours', $settings['window_hours']) }}" required>
                            <span class="form-helper-note">Lewat batas ini ajakan dianggap diabaikan.</span>
                        </div>
                    </div>

                    <div class="form-action-footer right-align">
                        <button type="submit" class="btn-primary-dark" id="ulasanSimpanPengaturan">Simpan Pengaturan</button>
                    </div>
                </form>
            @else
                <ul class="ulasan-settings-readonly">
                    <li>Ajakan: <strong>{{ $settings['enabled'] ? 'Aktif' : 'Nonaktif' }}</strong></li>
                    <li>Muncul tiap <strong>{{ $settings['every_sessions'] }}</strong> sesi berakhir</li>
                    <li>Batas menjawab <strong>{{ $settings['window_hours'] }}</strong> jam</li>
                </ul>
            @endif
        </section>
    </div>

    {{-- REVIEW LIST --}}
    <section class="content-panel" id="ulasanDaftar">
        <div class="panel-heading-row">
            <div>
                <h3>Daftar Ulasan</h3>
                <p>{{ number_format($reviews->total(), 0, ',', '.') }} data sesuai filter</p>
            </div>
        </div>

        <form method="GET" action="{{ route('ulasan') }}" class="ulasan-filter-bar" id="ulasanFilter">
            <input type="search" name="q" class="form-control-clean" placeholder="Cari komentar, nama, nomor WA..." value="{{ $filters['q'] }}" aria-label="Cari ulasan">
            <select name="rating" class="form-control-clean" aria-label="Filter rating">
                <option value="">Semua Rating</option>
                @foreach ([5, 4, 3, 2, 1] as $star)
                    <option value="{{ $star }}" @selected((string) $filters['rating'] === (string) $star)>{{ $star }} bintang</option>
                @endforeach
            </select>
            <select name="status" class="form-control-clean" aria-label="Filter status">
                <option value="">Sudah dinilai</option>
                <option value="{{ \App\Http\Controllers\UlasanController::ALL }}" @selected($filters['status'] === \App\Http\Controllers\UlasanController::ALL)>Semua ajakan</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ $status }}</option>
                @endforeach
            </select>
            <input type="date" name="dari" class="form-control-clean" value="{{ $filters['dari'] }}" aria-label="Dari tanggal">
            <input type="date" name="sampai" class="form-control-clean" value="{{ $filters['sampai'] }}" aria-label="Sampai tanggal">
            <button type="submit" class="btn-primary-dark">Terapkan</button>
            <a href="{{ route('ulasan') }}" class="btn-outline">Reset</a>
        </form>

        <div class="table-responsive">
            <table class="clean-data-table" id="ulasanTable">
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Pemohon</th>
                        <th>Rating</th>
                        <th>Ulasan</th>
                        <th>Pemicu</th>
                        <th>Status</th>
                        @if ($canManage)<th style="text-align: right;">Aksi</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reviews as $review)
                        <tr data-review-id="{{ $review->id }}">
                            <td class="text-muted ulasan-nowrap">{{ ($review->rated_at ?? $review->prompted_at)->translatedFormat('d M Y H:i') }}</td>
                            <td>
                                <div class="font-medium">{{ $review->conversation?->user_name ?: 'Tanpa nama' }}</div>
                                <div class="text-muted">{{ $review->whatsapp_number ?? '-' }}</div>
                            </td>
                            <td class="ulasan-nowrap">
                                @if ($review->rating)
                                    <span class="rating-stars" title="{{ $review->rating }} dari 5">@for ($i = 1; $i <= 5; $i++)<span class="{{ $i <= $review->rating ? 'is-on' : '' }}">★</span>@endfor</span>
                                    <span class="rating-number">{{ $review->rating }}</span>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td class="ulasan-comment">{{ $review->comment ?? '-' }}</td>
                            <td class="text-muted">
                                {{ \App\Models\BotReview::TRIGGER_LABELS[$review->trigger] ?? $review->trigger }}
                                @if ($review->ticket)<div>{{ $review->ticket->ticket_number }}</div>@endif
                            </td>
                            <td><span class="badge-status-pill {{ $statusClass($review->status) }}">{{ $review->status }}</span></td>
                            @if ($canManage)
                                <td><div class="ulasan-actions">
                                    @if ($review->conversation)
                                        <a href="{{ route('percakapan', ['id' => $review->conversation_id]) }}" class="btn-table-action">Percakapan</a>
                                    @endif
                                    <form method="POST" action="{{ route('ulasan.destroy', $review) }}" class="ulasan-inline-form" onsubmit="return confirm('Hapus ulasan ini? Tindakan tidak dapat dibatalkan.');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-danger-outline btn-sm" aria-label="Hapus ulasan {{ $review->id }}">Hapus</button>
                                    </form>
                                </div></td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canManage ? 7 : 6 }}" class="text-muted" style="text-align: center; padding: 24px;">
                                Belum ada ulasan sesuai filter.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($reviews->hasPages())
            <nav class="ulasan-pagination" aria-label="Halaman ulasan">
                @if ($reviews->onFirstPage())
                    <span class="btn-outline is-disabled">‹ Sebelumnya</span>
                @else
                    <a class="btn-outline" href="{{ $reviews->previousPageUrl() }}" rel="prev">‹ Sebelumnya</a>
                @endif
                <span class="text-muted">Halaman {{ $reviews->currentPage() }} dari {{ $reviews->lastPage() }}</span>
                @if ($reviews->hasMorePages())
                    <a class="btn-outline" href="{{ $reviews->nextPageUrl() }}" rel="next">Berikutnya ›</a>
                @else
                    <span class="btn-outline is-disabled">Berikutnya ›</span>
                @endif
            </nav>
        @endif
    </section>

@endsection

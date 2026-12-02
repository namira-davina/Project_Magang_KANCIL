<?php

namespace Tests\Feature;

use App\Models\BotSetting;
use App\Models\Complaint;
use App\Models\EscalationLog;
use App\Models\Faq;
use App\Models\Message;
use App\Services\MonthlyReport;
use App\Services\ReportExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BotHelpers;
use Tests\Concerns\CreatesData;
use Tests\TestCase;

/**
 * Statistik jawaban di luar jam kerja + filter periode (harian/mingguan/bulanan/tahunan) di laporan.
 * Jam kerja: Senin–Kamis 08.00–16.00 WIB, Jumat 08.00–16.30 WIB; Sabtu, Minggu, dan hari libur nasional tutup.
 */
class LaporanLuarJamKerjaTest extends TestCase
{
    use BotHelpers, CreatesData, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'Asia/Jakarta'));
        $this->actingAsAdmin();
        $this->startChat();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function answer(string $sender, string $at, array $extra = []): Message
    {
        return $this->chat->messages()->create(array_merge([
            'sender_type' => $sender, 'message_text' => 'x', 'sent_at' => Carbon::parse($at, 'Asia/Jakarta'),
        ], $extra));
    }

    private function faqId(): int
    {
        return Faq::firstOrCreate(['code' => 'PSP-001'], ['question' => 'Syarat?', 'answer' => 'a'])->id;
    }

    private function outside(string $query): array
    {
        return $this->get(route('laporan').'?'.$query)->assertOk()->viewData('luarJamKerja');
    }

    public static function moments(): array
    {
        return [
            'Senin 07:59 tutup' => ['2026-11-16 07:59:59', 1],
            'Senin 08:00 buka' => ['2026-11-16 08:00:00', 0],
            'Senin 12:00 buka' => ['2026-11-16 12:00:00', 0],
            'Kamis 15:59 buka' => ['2026-11-19 15:59:59', 0],
            'Kamis 16:00 tutup' => ['2026-11-19 16:00:00', 1],
            'Selasa 00:00 tutup' => ['2026-11-17 00:00:00', 1],
            'Selasa 23:59 tutup' => ['2026-11-17 23:59:59', 1],
            'Jumat 16:00 buka' => ['2026-11-20 16:00:00', 0],
            'Jumat 16:29 buka' => ['2026-11-20 16:29:59', 0],
            'Jumat 16:30 tutup' => ['2026-11-20 16:30:00', 1],
            'Sabtu 10:00 tutup' => ['2026-11-21 10:00:00', 1],
            'Minggu 10:00 tutup' => ['2026-11-22 10:00:00', 1],
            'Libur Senin 17 Agustus' => ['2026-08-17 10:00:00', 1],
            'Libur Jumat Natal 25 Des' => ['2026-12-25 10:00:00', 1],
            'Cuti bersama Kamis 24 Des' => ['2026-12-24 09:00:00', 1],
            'Hari biasa sebelum libur (Rabu 23 Des) buka' => ['2026-12-23 09:00:00', 0],
            'Libur 2027 (Imlek, Jumat 5 Feb cuti bersama)' => ['2027-02-05 10:00:00', 1],
        ];
    }

    #[DataProvider('moments')]
    public function test_jam_kerja_boundaries_and_holidays(string $at, int $expected): void
    {
        $this->answer('ai', $at);

        $date = substr($at, 0, 10);
        $result = $this->outside("periode=harian&tanggal={$date}");

        $this->assertSame($expected, $result['total'], "ai {$at}");
        $this->assertSame($expected, $result['otomatis']);
        $this->assertSame(0, $result['petugas']);
    }

    public function test_only_delivered_answers_are_counted_by_sender_type(): void
    {
        $faq = $this->faqId();
        $night = '2026-11-21 21:00:00'; // Sabtu malam

        $this->answer('ai', $night);                                      // otomatis
        $this->answer('bot', $night, ['faq_id' => $faq]);                  // otomatis (FAQ)
        $this->answer('bot', $night);                                      // menu/sapaan: bukan jawaban FAQ
        $this->answer('petugas', $night);                                  // petugas
        $this->answer('user', $night, ['faq_id' => $faq]);                 // pertanyaan pemohon
        $this->answer('system', $night);                                   // pesan sistem
        $this->answer('ai', $night, ['delivery_status' => 'failed']);      // gagal kirim
        $this->answer('petugas', $night, ['delivery_status' => 'failed']);
        $this->answer('ai', $night, ['delivery_status' => 'queued']);      // antre kirim: dihitung
        $this->answer('ai', $night, ['delivery_status' => 'sent']);
        $this->answer('ai', $night, ['delivery_status' => 'delivered']);
        $this->answer('petugas', $night, ['delivery_status' => 'read']);

        $this->assertSame(
            ['otomatis' => 5, 'petugas' => 2, 'total' => 7, 'semua' => 7, 'persen' => 100.0],
            $this->outside('periode=harian&tanggal=2026-11-21'),
        );
    }

    public function test_in_hours_answers_are_not_counted_even_with_many_messages(): void
    {
        foreach (range(0, 20) as $i) {
            $this->answer('ai', '2026-11-17 09:'.str_pad((string) ($i * 2), 2, '0', STR_PAD_LEFT).':00');
        }
        $this->answer('ai', '2026-11-17 18:00:00');

        $this->assertSame(1, $this->outside('periode=harian&tanggal=2026-11-17')['total']);
    }

    public function test_custom_working_hours_from_bot_settings(): void
    {
        BotSetting::updateOrCreate(['setting_key' => 'working_hours_start'], ['setting_value' => '07:30']);
        BotSetting::updateOrCreate(['setting_key' => 'working_hours_end'], ['setting_value' => '12:00']);
        BotSetting::updateOrCreate(['setting_key' => 'working_hours_end_friday'], ['setting_value' => '11:00']);

        $this->answer('ai', '2026-11-16 07:45:00'); // buka (mulai 07.30)
        $this->answer('ai', '2026-11-16 13:00:00'); // tutup (selesai 12.00)
        $this->answer('ai', '2026-11-20 11:30:00'); // Jumat tutup 11.00

        $this->assertSame(1, $this->outside('periode=harian&tanggal=2026-11-16')['total']);
        $this->assertSame(1, $this->outside('periode=harian&tanggal=2026-11-20')['total']);
    }

    public function test_default_period_is_monthly_and_matches_explicit_monthly(): void
    {
        $this->answer('ai', '2026-11-21 10:00:00'); // Sabtu November
        $this->answer('ai', '2026-10-31 10:00:00'); // Sabtu Oktober

        $default = $this->get(route('laporan'))->assertOk();
        $explicit = $this->get(route('laporan', ['periode' => 'bulanan', 'bulan' => 11, 'tahun' => 2026]));

        $this->assertSame('bulanan', $default->viewData('periode'));
        $this->assertSame('Laporan Bulanan', $default->viewData('periodTitle'));
        $this->assertSame('November 2026', $default->viewData('periodLabel'));
        $this->assertSame(1, $default->viewData('luarJamKerja')['total']);
        $this->assertSame($default->viewData('luarJamKerja'), $explicit->viewData('luarJamKerja'));
    }

    public function test_legacy_month_year_links_still_work_without_periode(): void
    {
        $this->answer('ai', '2026-10-31 10:00:00');

        $r = $this->get(route('laporan', ['bulan' => 10, 'tahun' => 2026]))->assertOk();

        $this->assertSame('bulanan', $r->viewData('periode'));
        $this->assertSame('Oktober 2026', $r->viewData('periodLabel'));
        $this->assertSame(1, $r->viewData('luarJamKerja')['total']);
    }

    public function test_monthly_boundaries_use_wib_midnight(): void
    {
        $this->answer('ai', '2026-11-30 23:59:59'); // Senin malam: November
        $this->answer('ai', '2026-12-01 00:00:00'); // Selasa dini hari: Desember

        $this->assertSame(1, $this->outside('periode=bulanan&bulan=11&tahun=2026')['total']);
        $this->assertSame(1, $this->outside('periode=bulanan&bulan=12&tahun=2026')['total']);
        $this->assertSame(2, $this->outside('periode=tahunan&tahun=2026')['total']);
    }

    public function test_weekly_period_is_monday_to_sunday(): void
    {
        $this->answer('ai', '2026-11-15 23:59:59'); // Minggu sebelumnya
        $this->answer('ai', '2026-11-16 07:00:00'); // Senin: awal minggu
        $this->answer('ai', '2026-11-21 10:00:00'); // Sabtu
        $this->answer('ai', '2026-11-22 23:59:59'); // Minggu: akhir minggu
        $this->answer('ai', '2026-11-23 00:00:00'); // Senin berikutnya
        $this->answer('ai', '2026-11-18 10:00:00'); // Rabu jam kerja: tidak dihitung

        // Tanggal mana pun di minggu itu memberi hasil yang sama.
        foreach (['2026-11-16', '2026-11-18', '2026-11-22'] as $date) {
            $r = $this->get(route('laporan', ['periode' => 'mingguan', 'tanggal' => $date]))->assertOk();
            $this->assertSame(3, $r->viewData('luarJamKerja')['total'], "tanggal {$date}");
            $this->assertSame('16 – 22 November 2026', $r->viewData('periodLabel'));
            $this->assertSame('Laporan Mingguan', $r->viewData('periodTitle'));
        }
    }

    public function test_daily_period_defaults_to_today(): void
    {
        $this->answer('ai', '2026-11-20 17:00:00'); // hari ini (Jumat) 17.00
        $this->answer('ai', '2026-11-19 17:00:00'); // kemarin

        $r = $this->get(route('laporan', ['periode' => 'harian']))->assertOk();

        $this->assertSame('20 November 2026', $r->viewData('periodLabel'));
        $this->assertSame(1, $r->viewData('luarJamKerja')['total']);
    }

    public function test_yearly_period_sums_the_whole_year(): void
    {
        $this->answer('ai', '2026-01-03 10:00:00');   // Sabtu
        $this->answer('petugas', '2026-08-17 10:00:00'); // libur
        $this->answer('ai', '2026-12-31 23:00:00');
        $this->answer('ai', '2025-12-31 23:00:00');   // tahun lain
        $this->answer('ai', '2027-01-01 10:00:00');   // tahun lain

        $r = $this->get(route('laporan', ['periode' => 'tahunan', 'tahun' => 2026]))->assertOk();

        $this->assertSame(['otomatis' => 2, 'petugas' => 1, 'total' => 3, 'semua' => 3, 'persen' => 100.0], $r->viewData('luarJamKerja'));
        $this->assertSame('2026', $r->viewData('periodLabel'));
        $this->assertSame('Laporan Tahunan', $r->viewData('periodTitle'));
    }

    public function test_other_figures_follow_the_selected_period(): void
    {
        $faq = $this->faqId();
        $this->answer('user', '2026-11-16 09:00:00', ['faq_id' => $faq]);
        $this->answer('user', '2026-11-17 09:00:00', ['faq_id' => $faq]);
        $this->answer('bot', '2026-11-17 09:00:05', ['faq_id' => $faq]);

        $day = $this->get(route('laporan', ['periode' => 'harian', 'tanggal' => '2026-11-17']));
        $week = $this->get(route('laporan', ['periode' => 'mingguan', 'tanggal' => '2026-11-17']));

        $this->assertSame(1, $day->viewData('totalPertanyaan'));
        $this->assertSame(1, $day->viewData('terjawabOtomatis'));
        $this->assertSame(2, $week->viewData('totalPertanyaan'));
        $this->assertSame(1, $week->viewData('terjawabOtomatis'));
    }

    public function test_empty_period_shows_zero(): void
    {
        $r = $this->get(route('laporan', ['periode' => 'harian', 'tanggal' => '2026-03-03']))->assertOk();

        $this->assertSame(['otomatis' => 0, 'petugas' => 0, 'total' => 0, 'semua' => 0, 'persen' => null], $r->viewData('luarJamKerja'));
        $r->assertSee('id="laporanLuarJam"', false);
    }

    public function test_page_renders_card_table_filter_and_schedule(): void
    {
        $this->answer('ai', '2026-11-21 10:00:00');
        $this->answer('petugas', '2026-11-21 11:00:00');

        $r = $this->get(route('laporan', ['periode' => 'harian', 'tanggal' => '2026-11-21']))->assertOk();

        $r->assertSee('Dijawab di Luar Jam Kerja')
            ->assertSee('id="laporanLuarJam"', false)
            ->assertSee('otomatis 1 · petugas 1', false)
            ->assertSee('id="tableLuarJamLaporan"', false)
            ->assertSee('Rekap Jawaban di Luar Jam Kerja')
            ->assertSee('Senin–Kamis pukul 08.00–16.00 WIB dan Jumat pukul 08.00–16.30 WIB')
            ->assertSee('id="filterPeriode"', false)
            ->assertSee('id="filterTanggal"', false)
            ->assertSee('value="2026-11-21"', false)
            ->assertSee('<h1>Laporan Harian</h1>', false);

        foreach (['harian', 'mingguan', 'bulanan', 'tahunan'] as $type) {
            $r->assertSee('value="'.$type.'"', false);
        }
    }

    public function test_filter_inputs_visible_per_period(): void
    {
        $monthly = $this->get(route('laporan'))->getContent();
        $this->assertMatchesRegularExpression('/id="groupTanggal"[^>]*\bhidden\b/', $monthly);
        $this->assertDoesNotMatchRegularExpression('/id="groupBulan"[^>]*\bhidden\b/', $monthly);
        $this->assertDoesNotMatchRegularExpression('/id="groupTahun"[^>]*\bhidden\b/', $monthly);

        $yearly = $this->get(route('laporan', ['periode' => 'tahunan']))->getContent();
        $this->assertMatchesRegularExpression('/id="groupBulan"[^>]*\bhidden\b/', $yearly);
        $this->assertDoesNotMatchRegularExpression('/id="groupTahun"[^>]*\bhidden\b/', $yearly);

        $weekly = $this->get(route('laporan', ['periode' => 'mingguan']))->getContent();
        $this->assertDoesNotMatchRegularExpression('/id="groupTanggal"[^>]*\bhidden\b/', $weekly);
        $this->assertMatchesRegularExpression('/id="groupBulan"[^>]*\bhidden\b/', $weekly);
        $this->assertMatchesRegularExpression('/id="groupTahun"[^>]*\bhidden\b/', $weekly);
        $this->assertStringContainsString('MINGGU YANG MEMUAT:', $weekly);
    }

    public function test_chart_highlight_depends_on_period(): void
    {
        $this->assertStringContainsString('selectedIndex: 10,', $this->get(route('laporan'))->getContent());
        $this->assertStringContainsString('selectedIndex: -1,', $this->get(route('laporan', ['periode' => 'tahunan']))->getContent());
        $this->assertStringContainsString('selectedIndex: 2,', $this->get(route('laporan', ['periode' => 'harian', 'tanggal' => '2026-03-03']))->getContent());
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_are_rejected(array $query, string $field): void
    {
        $this->get(route('laporan', $query))->assertSessionHasErrors($field);
    }

    public static function invalidFilters(): array
    {
        return [
            'periode asing' => [['periode' => 'kuartalan'], 'periode'],
            'periode injeksi' => [['periode' => "harian'; DROP TABLE messages;--"], 'periode'],
            'tanggal bukan tanggal' => [['periode' => 'harian', 'tanggal' => 'kemarin'], 'tanggal'],
            'tanggal format salah' => [['periode' => 'harian', 'tanggal' => '20-11-2026'], 'tanggal'],
            'tanggal mustahil' => [['periode' => 'harian', 'tanggal' => '2026-02-30'], 'tanggal'],
            'tanggal terlalu lama' => [['periode' => 'harian', 'tanggal' => '1999-12-31'], 'tanggal'],
            'tanggal terlalu jauh' => [['periode' => 'harian', 'tanggal' => '2101-01-01'], 'tanggal'],
            'bulan 0' => [['bulan' => 0], 'bulan'],
            'tahun array' => [['tahun' => ['2026']], 'tahun'],
        ];
    }

    public function test_leap_day_and_year_boundary_weeks_render(): void
    {
        $this->answer('ai', '2028-02-29 10:00:00'); // Selasa kabisat, jam kerja
        $this->answer('ai', '2027-01-02 10:00:00'); // Sabtu, minggu lintas tahun

        $leap = $this->get(route('laporan', ['periode' => 'harian', 'tanggal' => '2028-02-29']))->assertOk();
        $this->assertSame('29 Februari 2028', $leap->viewData('periodLabel'));
        $this->assertSame(0, $leap->viewData('luarJamKerja')['total']);

        $week = $this->get(route('laporan', ['periode' => 'mingguan', 'tanggal' => '2026-12-31']))->assertOk();
        $this->assertSame('28 Desember 2026 – 3 Januari 2027', $week->viewData('periodLabel'));
        $this->assertSame(1, $week->viewData('luarJamKerja')['total']);
    }

    public function test_service_counts_without_http_layer(): void
    {
        $this->answer('ai', '2026-11-21 10:00:00');
        $report = app(MonthlyReport::class);

        $this->assertSame(
            ['otomatis' => 1, 'petugas' => 0, 'total' => 1, 'semua' => 1, 'persen' => 100.0],
            $report->outsideHoursAnswers(Carbon::parse('2026-11-01', 'Asia/Jakarta')->startOfDay(), Carbon::parse('2026-11-30', 'Asia/Jakarta')->endOfDay()),
        );
        $this->assertSame(1, $report->build(11, 2026)['luarJamKerja']['total']);
    }

    public function test_percentages_on_cards_and_export_payload(): void
    {
        $faq = $this->faqId();

        // 4 pertanyaan; jawaban terkirim: AI 10.00 (buka), bot FAQ 18.00 (tutup), petugas 19.00 (tutup); AI 20.00 gagal kirim.
        foreach (['09:00', '09:10', '09:20', '09:30'] as $time) {
            $this->answer('user', "2026-11-17 {$time}:00", ['faq_id' => $faq]);
        }
        $this->answer('ai', '2026-11-17 10:00:00');
        $this->answer('bot', '2026-11-17 18:00:00', ['faq_id' => $faq]);
        $this->answer('petugas', '2026-11-17 19:00:00');
        $this->answer('ai', '2026-11-17 20:00:00', ['delivery_status' => 'failed']);
        EscalationLog::create(['conversation_id' => $this->chat->id, 'escalation_type' => 'user_request', 'escalation_code' => 'A2', 'escalated_at' => Carbon::parse('2026-11-17 09:40')]);
        foreach ([1, 2] as $i) {
            Complaint::create(['ticket_number' => 'ADU-202611-000'.$i, 'user_name' => 'a', 'whatsapp_number' => '1', 'complaint_text' => 'x',
                'status' => $i === 1 ? 'Selesai' : 'Menunggu', 'priority' => 'Tinggi', 'submitted_at' => Carbon::parse('2026-11-17 11:00'),
                'resolved_at' => $i === 1 ? Carbon::parse('2026-11-18 11:00') : null]);
        }

        $r = $this->get(route('laporan', ['periode' => 'harian', 'tanggal' => '2026-11-17']))->assertOk();

        $this->assertSame(['otomatis' => 1, 'petugas' => 1, 'total' => 2, 'semua' => 3, 'persen' => 66.7], $r->viewData('luarJamKerja'));
        $this->assertSame(['otomatis' => 75.0, 'eskalasi' => 25.0, 'pengaduan' => 50.0], $r->viewData('persen'));

        $r->assertSee('id="laporanPersenOtomatis"', false)->assertSee('75,0%')
            ->assertSee('id="laporanPersenEskalasi"', false)->assertSee('25,0%')
            ->assertSee('id="laporanPersenLuarJam"', false)->assertSee('66,7%')
            ->assertSee('id="laporanPersenPengaduan"', false)->assertSee('50,0%');

        $export = $r->viewData('exportData');
        $this->assertSame('Laporan Harian KANCIL SAPA', $export['meta']['title']);
        $this->assertSame('17 November 2026', $export['meta']['rangeLabel']);
        $this->assertStringContainsString('(admin)', $export['meta']['generatedBy']);
        $this->assertSame([['Jenis periode', 'Harian'], ['Periode terpilih', '17 November 2026'], ['Rentang tanggal', '17 November 2026'], ['Zona waktu', 'WIB (Asia/Jakarta)']], $export['filters']);
        $this->assertCount(5, $export['kpi']);
        $this->assertSame(['Total Pertanyaan', 4, null], array_slice($export['kpi'][0], 0, 3));
        $this->assertSame(['Terjawab Otomatis', 3, 75.0], array_slice($export['kpi'][1], 0, 3));
        $this->assertSame(['Dijawab di Luar Jam Kerja', 2, 66.7], array_slice($export['kpi'][3], 0, 3));
        $this->assertSame(['Total Pengaduan', 2, 50.0], array_slice($export['kpi'][4], 0, 3));
        $this->assertSame(66.7, $export['luarJamPersen']);
        $this->assertSame(['Selesai ditangani', 1, 50.0], $export['pengaduan'][1]);
        $this->assertCount(12, $export['tren']['labels']);
        $this->assertSame(10, $export['tren']['selected']);
    }

    public function test_percentages_are_null_when_denominator_is_zero(): void
    {
        $r = $this->get(route('laporan', ['periode' => 'harian', 'tanggal' => '2026-03-03']))->assertOk();

        $this->assertSame(['otomatis' => null, 'eskalasi' => null, 'pengaduan' => null], $r->viewData('persen'));
        $this->assertNull($r->viewData('luarJamKerja')['persen']);
        $r->assertSee('id="laporanPersenOtomatis"', false);
        $this->assertSame([null, null, null, null], array_map(fn ($k) => $k[2], array_slice($r->viewData('exportData')['kpi'], 1)));
    }

    public function test_percent_helper_rounds_to_one_decimal(): void
    {
        $this->assertSame(66.7, MonthlyReport::percent(2, 3));
        $this->assertSame(33.3, MonthlyReport::percent(1, 3));
        $this->assertSame(100.0, MonthlyReport::percent(5, 5));
        $this->assertSame(0.0, MonthlyReport::percent(0, 5));
        $this->assertNull(MonthlyReport::percent(3, 0));
    }

    public function test_export_assets_are_loaded_and_payload_handles_missing_user(): void
    {
        $r = $this->get(route('laporan'))->assertOk();

        $r->assertSee('js/laporan-export.js', false)->assertSee('exceljs', false)->assertDontSee('xlsx.full.min.js', false);

        $payload = ReportExport::payload($this->reportData(), null);
        $this->assertSame('-', $payload['meta']['generatedBy']);
        $this->assertSame('Kantor Imigrasi Kelas I TPI Cilacap', $payload['meta']['institution']);
    }

    private function reportData(): array
    {
        return app(MonthlyReport::class)->build(11, 2026);
    }

    public function test_access_control_still_applies(): void
    {
        $this->actingAs($this->makeUser(['role' => 'petugas', 'username' => 'p2', 'email' => 'p2@x.id']));

        $this->get(route('laporan', ['periode' => 'harian']))->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        auth()->logout();

        $this->get(route('laporan', ['periode' => 'harian']))->assertRedirect();
    }
}

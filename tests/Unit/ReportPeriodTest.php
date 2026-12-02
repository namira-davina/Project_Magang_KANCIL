<?php

namespace Tests\Unit;

use App\Services\ReportPeriod;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportPeriodTest extends TestCase
{
    public static function ranges(): array
    {
        return [
            'harian' => ['harian', '2026-11-18 13:45', '2026-11-18 00:00:00', '2026-11-18 23:59:59', '18 November 2026'],
            'mingguan Rabu' => ['mingguan', '2026-11-18 13:45', '2026-11-16 00:00:00', '2026-11-22 23:59:59', '16 – 22 November 2026'],
            'mingguan Senin (awal)' => ['mingguan', '2026-11-16 00:00', '2026-11-16 00:00:00', '2026-11-22 23:59:59', '16 – 22 November 2026'],
            'mingguan Minggu (akhir)' => ['mingguan', '2026-11-22 23:59', '2026-11-16 00:00:00', '2026-11-22 23:59:59', '16 – 22 November 2026'],
            'mingguan lintas bulan' => ['mingguan', '2026-11-30 09:00', '2026-11-30 00:00:00', '2026-12-06 23:59:59', '30 November – 6 Desember 2026'],
            'mingguan lintas tahun' => ['mingguan', '2026-12-31 09:00', '2026-12-28 00:00:00', '2027-01-03 23:59:59', '28 Desember 2026 – 3 Januari 2027'],
            'bulanan' => ['bulanan', '2026-11-18 13:45', '2026-11-01 00:00:00', '2026-11-30 23:59:59', 'November 2026'],
            'bulanan Februari kabisat' => ['bulanan', '2028-02-10', '2028-02-01 00:00:00', '2028-02-29 23:59:59', 'Februari 2028'],
            'bulanan Februari biasa' => ['bulanan', '2026-02-10', '2026-02-01 00:00:00', '2026-02-28 23:59:59', 'Februari 2026'],
            'tahunan' => ['tahunan', '2026-06-15', '2026-01-01 00:00:00', '2026-12-31 23:59:59', '2026'],
        ];
    }

    #[DataProvider('ranges')]
    public function test_range_and_label(string $type, string $anchor, string $start, string $end, string $label): void
    {
        $period = ReportPeriod::for($type, Carbon::parse($anchor, 'Asia/Jakarta'));

        $this->assertSame($type, $period->type);
        $this->assertSame($start, $period->start->format('Y-m-d H:i:s'));
        $this->assertSame($end, $period->end->format('Y-m-d H:i:s'));
        $this->assertSame($label, $period->label);
        $this->assertSame('Asia/Jakarta', $period->start->getTimezone()->getName());
    }

    public function test_unknown_type_falls_back_to_monthly(): void
    {
        $period = ReportPeriod::for('kuartalan', Carbon::parse('2026-11-18', 'Asia/Jakarta'));

        $this->assertSame('bulanan', $period->type);
        $this->assertSame('November 2026', $period->label);
    }

    public function test_default_is_monthly_and_titles(): void
    {
        $this->assertSame('bulanan', ReportPeriod::DEFAULT);
        $this->assertSame(['harian', 'mingguan', 'bulanan', 'tahunan'], ReportPeriod::TYPES);
        $this->assertSame('Laporan Bulanan', ReportPeriod::for('bulanan', now())->title());
        $this->assertSame('Laporan Harian', ReportPeriod::for('harian', now())->title());
        $this->assertSame('Laporan Mingguan', ReportPeriod::for('mingguan', now())->title());
        $this->assertSame('Laporan Tahunan', ReportPeriod::for('tahunan', now())->title());
    }

    public function test_anchor_is_converted_to_app_timezone(): void
    {
        // 31 Okt 20:00 UTC = 1 Nov 03:00 WIB: sudah November di Jakarta.
        $period = ReportPeriod::for('bulanan', Carbon::parse('2026-10-31 20:00', 'UTC'));

        $this->assertSame('November 2026', $period->label);
        $this->assertSame('2026-11-01 00:00:00', $period->start->format('Y-m-d H:i:s'));
    }

    public function test_does_not_mutate_anchor(): void
    {
        $anchor = Carbon::parse('2026-11-18 13:45', 'Asia/Jakarta');

        ReportPeriod::for('mingguan', $anchor);

        $this->assertSame('2026-11-18 13:45:00', $anchor->format('Y-m-d H:i:s'));
    }

    public static function rangeLabels(): array
    {
        return [
            'satu hari' => ['harian', '2026-03-07', '7 Maret 2026'],
            'minggu' => ['mingguan', '2026-03-04', '2 Maret 2026 s.d. 8 Maret 2026'],
            'bulan' => ['bulanan', '2026-03-15', '1 Maret 2026 s.d. 31 Maret 2026'],
            'tahun' => ['tahunan', '2026-03-15', '1 Januari 2026 s.d. 31 Desember 2026'],
        ];
    }

    #[DataProvider('rangeLabels')]
    public function test_range_label(string $type, string $anchor, string $expected): void
    {
        $this->assertSame($expected, ReportPeriod::for($type, Carbon::parse($anchor, 'Asia/Jakarta'))->rangeLabel());
    }
}

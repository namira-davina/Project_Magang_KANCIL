<?php

namespace App\Http\Controllers;

use App\Services\MonthlyReport;
use App\Services\ReportExport;
use App\Services\ReportPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Laporan rekapitulasi layanan, pengaduan, dan performa bot per hari, minggu, bulan (bawaan), atau tahun.
 */
class LaporanController extends Controller
{
    private const MIN_YEAR = 2020;

    private const MAX_YEAR = 2100;

    public function index(Request $request, MonthlyReport $report)
    {
        $validated = $request->validate([
            'periode' => ['nullable', Rule::in(ReportPeriod::TYPES)],
            'tanggal' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.self::MIN_YEAR.'-01-01', 'before_or_equal:'.self::MAX_YEAR.'-12-31'],
            'bulan' => ['nullable', 'integer', 'between:1,12'],
            'tahun' => ['nullable', 'integer', 'between:'.self::MIN_YEAR.','.self::MAX_YEAR],
        ]);

        $type = $validated['periode'] ?? ReportPeriod::DEFAULT;
        $today = now();
        $date = isset($validated['tanggal']) ? Carbon::createFromFormat('Y-m-d', $validated['tanggal'])->startOfDay() : $today->copy()->startOfDay();
        $month = (int) ($validated['bulan'] ?? $today->month);
        $year = (int) ($validated['tahun'] ?? $today->year);

        $anchor = match ($type) {
            ReportPeriod::DAILY, ReportPeriod::WEEKLY => $date,
            ReportPeriod::YEARLY => Carbon::create($year, 1, 1),
            default => Carbon::create($year, $month, 1),
        };

        $period = ReportPeriod::for($type, $anchor);
        $data = $report->forPeriod($period);

        return view('laporan.index', [
            ...$data,
            'tanggal' => $date->toDateString(),
            'exportData' => ReportExport::payload($data, $request->user()),
            'monthNames' => MonthlyReport::MONTHS,
            'periodTypes' => ReportPeriod::TYPES,
            'years' => range(min($data['year'], (int) $today->year) - 1, max($data['year'], (int) $today->year) + 1),
        ]);
    }
}

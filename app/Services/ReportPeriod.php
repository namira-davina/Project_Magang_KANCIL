<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Rentang waktu laporan: harian, mingguan (Senin–Minggu), bulanan, atau tahunan, dalam zona WIB.
 */
final class ReportPeriod
{
    public const DAILY = 'harian';

    public const WEEKLY = 'mingguan';

    public const MONTHLY = 'bulanan';

    public const YEARLY = 'tahunan';

    public const TYPES = [self::DAILY, self::WEEKLY, self::MONTHLY, self::YEARLY];

    public const DEFAULT = self::MONTHLY;

    public function __construct(
        public readonly string $type,
        public readonly Carbon $start,
        public readonly Carbon $end,
        public readonly string $label,
    ) {}

    /** Periode yang memuat tanggal $anchor. Jenis tak dikenal jatuh ke bulanan. */
    public static function for(string $type, CarbonInterface $anchor): self
    {
        $anchor = Carbon::instance($anchor)->setTimezone(config('app.timezone'));

        [$type, $start, $end] = match ($type) {
            self::DAILY => [self::DAILY, $anchor->copy()->startOfDay(), $anchor->copy()->endOfDay()],
            self::WEEKLY => [self::WEEKLY, $anchor->copy()->startOfWeek(Carbon::MONDAY), $anchor->copy()->endOfWeek(Carbon::SUNDAY)],
            self::YEARLY => [self::YEARLY, $anchor->copy()->startOfYear(), $anchor->copy()->endOfYear()],
            default => [self::MONTHLY, $anchor->copy()->startOfMonth(), $anchor->copy()->endOfMonth()],
        };

        return new self($type, $start, $end, self::label($type, $start, $end));
    }

    private static function label(string $type, Carbon $start, Carbon $end): string
    {
        $month = fn (Carbon $d) => MonthlyReport::MONTHS[$d->month];

        return match ($type) {
            self::DAILY => "{$start->day} {$month($start)} {$start->year}",
            self::WEEKLY => self::weekLabel($start, $end),
            self::YEARLY => (string) $start->year,
            default => $month($start).' '.$start->year,
        };
    }

    private static function weekLabel(Carbon $start, Carbon $end): string
    {
        $month = fn (Carbon $d) => MonthlyReport::MONTHS[$d->month];

        if ($start->year !== $end->year) {
            return "{$start->day} {$month($start)} {$start->year} – {$end->day} {$month($end)} {$end->year}";
        }

        if ($start->month !== $end->month) {
            return "{$start->day} {$month($start)} – {$end->day} {$month($end)} {$end->year}";
        }

        return "{$start->day} – {$end->day} {$month($end)} {$end->year}";
    }

    /** Rentang tanggal lengkap, mis. "1 Maret 2026 s.d. 31 Maret 2026" (satu hari: "7 Maret 2026"). */
    public function rangeLabel(): string
    {
        $format = fn (Carbon $d) => "{$d->day} ".MonthlyReport::MONTHS[$d->month]." {$d->year}";

        return $this->start->isSameDay($this->end) ? $format($this->start) : $format($this->start).' s.d. '.$format($this->end);
    }

    /** Judul halaman: "Laporan Bulanan", "Laporan Harian", dst. */
    public function title(): string
    {
        return 'Laporan '.ucfirst($this->type);
    }
}

<?php

namespace App\Services;

use App\Models\User;

/**
 * Data ekspor laporan (Excel/PDF) yang dibaca JavaScript. Semua angka mentah (bukan string berformat)
 * agar Excel menyimpannya sebagai angka; teks yang sudah berformat hanya untuk nilai gabungan (mis. "12 menit").
 */
final class ReportExport
{
    public const INSTITUTION = 'Kantor Imigrasi Kelas I TPI Cilacap';

    public const SYSTEM = 'KANCIL SAPA';

    /**
     * @param  array<string, mixed>  $data  hasil MonthlyReport::forPeriod()
     * @return array<string, mixed>
     */
    public static function payload(array $data, ?User $user): array
    {
        $luar = $data['luarJamKerja'];
        $antrean = $data['antrean'];
        $tiket = $data['tiket'];
        $pertanyaan = (int) $data['totalPertanyaan'];

        return [
            'meta' => [
                'title' => $data['periodTitle'].' '.self::SYSTEM,
                'institution' => self::INSTITUTION,
                'periodType' => ucfirst($data['periode']),
                'periodLabel' => $data['periodLabel'],
                'rangeLabel' => $data['rangeLabel'],
                'serviceHours' => $data['jamLayanan'],
                'generatedBy' => $user ? trim($user->name.' ('.$user->role.')') : '-',
                'timezone' => 'Asia/Jakarta',
            ],
            'filters' => [
                ['Jenis periode', ucfirst($data['periode'])],
                ['Periode terpilih', $data['periodLabel']],
                ['Rentang tanggal', $data['rangeLabel']],
                ['Zona waktu', 'WIB (Asia/Jakarta)'],
            ],
            'kpi' => [
                ['Total Pertanyaan', $pertanyaan, null, 'Pesan masuk dari pemohon pada periode.'],
                ['Terjawab Otomatis', (int) $data['terjawabOtomatis'], $data['persen']['otomatis'], 'Persen dari seluruh jawaban (bot FAQ + AI + petugas). Otomatis = bot FAQ + AI.'],
                ['Dieskalasi ke Petugas', (int) $data['totalEskalasi'], $data['persen']['eskalasi'], 'Persen dari total pertanyaan.'],
                ['Dijawab di Luar Jam Kerja', (int) $luar['total'], $luar['persen'], 'Persen dari seluruh jawaban terkirim ('.$luar['semua'].' jawaban).'],
                ['Total Pengaduan', (int) $data['totalPengaduan'], $data['persen']['pengaduan'], 'Persen dari total pertanyaan.'],
            ],
            'luarJam' => [
                ['Dijawab otomatis (bot FAQ dan AI)', (int) $luar['otomatis']],
                ['Dijawab petugas', (int) $luar['petugas']],
                ['Total dijawab di luar jam kerja', (int) $luar['total']],
                ['Seluruh jawaban terkirim pada periode', (int) $luar['semua']],
            ],
            'luarJamPersen' => $luar['persen'],
            'faq' => $data['topFaq']->map(fn ($r) => [$r->code, $r->question, $r->category ?? '-', (int) $r->jumlah])->values()->all(),
            'eskalasi' => $data['eskalasiPerKode']->map(fn ($r) => [$r->kode, $r->keterangan, $r->prioritas, (int) $r->jumlah])->values()->all(),
            'pengaduan' => [
                ['Total pengaduan masuk', (int) $data['totalPengaduan'], null],
                ['Selesai ditangani', (int) $tiket['selesai'], MonthlyReport::percent((int) $tiket['selesai'], (int) $data['totalPengaduan'])],
                ['Selesai tepat waktu (sesuai tenggat prioritas)', (int) $tiket['tepatWaktu'], MonthlyReport::percent((int) $tiket['tepatWaktu'], (int) $tiket['selesai'])],
                ['Dieskalasi ke level 2', (int) $tiket['level2'], MonthlyReport::percent((int) $tiket['level2'], (int) $data['totalPengaduan'])],
            ],
            'antrean' => [
                ['Total tiket masuk antrean', (string) $antrean['total']],
                ['Selesai ditangani', (string) $antrean['selesai']],
                ['Dibatalkan pemohon', (string) $antrean['batal']],
                ['Kedaluwarsa (tidak terlayani)', (string) $antrean['kedaluwarsa']],
                ['Masih terbuka', (string) $antrean['terbuka']],
                ['Rata-rata waktu tunggu sampai diambil petugas', $antrean['rata_tunggu_menit'] !== null ? $antrean['rata_tunggu_menit'].' menit' : '-'],
                ['Rata-rata lama penanganan', $antrean['rata_tangani_menit'] !== null ? $antrean['rata_tangani_menit'].' menit' : '-'],
                ['Direspons tepat waktu', $antrean['tepat_waktu'].' dari '.$antrean['direspons'].($antrean['persen_tepat_waktu'] !== null ? ' ('.$antrean['persen_tepat_waktu'].'%)' : '')],
            ],
            'tren' => [
                'year' => (int) $data['year'],
                'labels' => $data['chart']['labels'],
                'values' => $data['chart']['values'],
                'selected' => $data['periode'] === 'tahunan' ? -1 : (int) $data['month'] - 1,
            ],
        ];
    }
}

<?php

namespace App\Services\Bot;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Teks menu, jawaban, dan pesan standar. Menu dan jawaban paspor/izin tinggal meniru persis layanan WhatsApp
 * Kantor Imigrasi Kelas I Khusus Non TPI Bogor (kecuali Drive Thru dan persyaratan berdasarkan tujuan);
 * hanya identitas kantor (nama, alamat, jam, lokasi) memakai data Cilacap. Pilihan "Ketik *N* ...", 0 = menu utama;
 * setelah jawaban 9 = menu sebelumnya, 0 = menu utama, 1 = hubungi Petugas (feedback Imigrasi 23 Nov). Pesan MSG/PGD/eskalasi mengikuti Matriks Eskalasi (A1..C6).
 */
final class BotScript
{
    /** Footer navigasi standar pada setiap menu bertingkat. */
    public const FOOTER = "Ketik *9* untuk kembali ke menu sebelumnya\nKetik *0* untuk kembali ke menu utama";

    /** Pemisah visual antara isi jawaban dan footer aksi. */
    public const DIVIDER = '------------------------';

    /** Pilihan pemohon selama menunggu Petugas (bot tetap aktif, tidak diam). */
    public const QUEUE_OPTIONS = "Sambil menunggu, Anda dapat:\nKetik *0* kembali ke menu utama\nKetik *1* cek posisi antrean\nKetik *2* batalkan antrean";

    /**
     * Menu: judul (hanya untuk label petugas), jalur, induk, pilihan (angka => [label, tujuan]).
     * Tujuan: kode menu (M-xx), "ANS:<jalur>", "STATUS:<jalur>", "ESK:<jalur>" (masuk antrean petugas),
     * "BACK" (menu sebelumnya) atau "PGD-01" (alur pengaduan bot, tidak dipakai di menu utama gaya Bogor).
     * Menu Paspor mengikuti layanan WhatsApp Imigrasi Bogor (tanpa Drive Thru dan persyaratan berdasarkan tujuan) + Beda Data
     * (feedback Imigrasi 20 Nov). Menu Izin Tinggal mengikuti Dokumen Skenario 3.2 (bukan Bogor, feedback 20 Nov).
     * Kunci jalur jawaban dibuat stabil (data tiket/log lama tetap berlabel benar), tidak harus sama dengan angka pilihan.
     */
    public const MENUS = [
        'M-00' => ['title' => null, 'path' => '', 'parent' => null, 'options' => [
            '1' => ['Pelayanan Paspor WNI', 'M-01'],
            '2' => ['Pelayanan Izin Tinggal (For Foreigners)', 'M-08'],
            '3' => ['Layanan Pengaduan (Complaint Support)', 'ESK:3'],
        ]],
        'M-01' => ['title' => 'Pelayanan Paspor WNI', 'path' => '0', 'parent' => 'M-00', 'options' => [
            '1' => ['Biaya Paspor', 'ANS:0>1'],
            '2' => ['Persyaratan Paspor Baru', 'ANS:0>2'],
            '3' => ['Persyaratan Penggantian Paspor', 'ANS:0>3'],
            '4' => ['Persyaratan Paspor Anak', 'ANS:0>4'],
            '5' => ['Pendaftaran Paspor (M-Paspor)', 'ANS:0>5'],
            '6' => ['Layanan Prioritas Ramah HAM', 'ANS:0>6'],
            '7' => ['Permohonan Paspor Hilang', 'ANS:0>7'],
            '8' => ['Permohonan Paspor Rusak', 'ANS:0>8'],
            '9' => ['Permohonan Paspor Beda Data', 'ANS:0>12'],
            '10' => ['Penambahan Nama pada Paspor', 'ANS:0>9'],
            '11' => ['Cek Status Paspor', 'STATUS:0>10'],
            '12' => ['untuk kembali ke menu sebelumnya', 'BACK'],
        ]],
        'M-08' => ['title' => 'Pelayanan Izin Tinggal (For Foreigners)', 'path' => '1', 'parent' => 'M-00', 'options' => [
            '1' => ['Tarif Izin Tinggal dan Visa (Stay Permit & Visa Fees)', 'M-09'],
            '2' => ['Pelaporan WNA Meninggal (Death Report of a Foreigner)', 'M-10'],
            '3' => ['Lokasi Kami (Our Locations)', 'ANS:1>3'],
            '4' => ['untuk kembali ke menu sebelumnya', 'BACK'],
        ]],
        'M-09' => ['title' => 'Tarif Izin Tinggal dan Visa', 'path' => '1>1', 'parent' => 'M-08', 'options' => [
            '1' => ['Izin Masuk Kembali (Re-entry Permit)', 'ANS:1>1>1'],
            '2' => ['Izin Tinggal Kunjungan / ITK (Visit Stay Permit)', 'ANS:1>1>2'],
            '3' => ['Izin Tinggal Terbatas / ITAS (Limited Stay Permit)', 'ANS:1>1>3'],
            '4' => ['Izin Tinggal Tetap / ITAP (Permanent Stay Permit)', 'ANS:1>1>4'],
            '5' => ['Exit Permit Only (EPO)', 'ANS:1>1>5'],
            '6' => ['Visa Kunjungan Beberapa Kali Perjalanan (Multiple-Entry Visit Visa)', 'ANS:1>1>6'],
            '7' => ['untuk kembali ke menu sebelumnya', 'BACK'],
        ]],
        'M-10' => ['title' => 'Pelaporan WNA Meninggal', 'path' => '1>2', 'parent' => 'M-08', 'options' => [
            '1' => ['Pelapor dan Batas Waktu (Reporter & Deadline)', 'ANS:1>2>1'],
            '2' => ['Dokumen Pelaporan (Required Documents)', 'ANS:1>2>2'],
            '3' => ['Alur Pelaporan (Procedure)', 'ANS:1>2>3'],
            '4' => ['untuk kembali ke menu sebelumnya', 'BACK'],
        ]],
    ];

    /**
     * Jawaban per jalur menu Bogor. 'faq' = kode FAQ sumber (Inventarisasi 3.1, urut tampil); isi diambil dari tabel FAQ
     * lewat MenuAnswerResolver dan tunduk pada gate status (belum Aktif = Pesan 5). 'faq' null = dinamis (locationText()).
     * 'code' = kode Matriks Eskalasi bila pemohon memilih "hubungi Petugas" setelah jawaban itu (C1 = paspor hilang, C2 = anak,
     * C6 = WNA meninggal). 'pnbp' = baris tarif PNBP yang ditampilkan terpisah di bawah jawaban (config kancil.pnbp; feedback
     * Imigrasi 20 Nov: tarif dasar dan denda disebut sendiri-sendiri, tidak pernah dijumlahkan).
     */
    private const PNBP_PASPOR = ['paspor_5', 'paspor_10'];

    public const ANSWERS = [
        '0>1' => ['faq' => ['TRF-001', 'TRF-002', 'TRF-004', 'TRF-003', 'TRF-011'], 'code' => null],
        '0>2' => ['faq' => ['PSP-001'], 'code' => null, 'pnbp' => self::PNBP_PASPOR],
        '0>3' => ['faq' => ['PSP-002'], 'code' => null, 'pnbp' => self::PNBP_PASPOR],
        '0>4' => ['faq' => ['ANK-001', 'ANK-002', 'ANK-003', 'ANK-004', 'ANK-005', 'ANK-006', 'ANK-007', 'ANK-008', 'ANK-009'], 'code' => 'C2', 'pnbp' => ['paspor_5']],
        '0>5' => ['faq' => ['PSP-013'], 'code' => null, 'pnbp' => self::PNBP_PASPOR],
        '0>6' => ['faq' => ['LYK-002'], 'code' => null, 'pnbp' => self::PNBP_PASPOR],
        '0>7' => ['faq' => ['PSP-011'], 'code' => 'C1', 'pnbp' => [...self::PNBP_PASPOR, 'denda_hilang']],
        '0>8' => ['faq' => ['PSP-014'], 'code' => null, 'pnbp' => [...self::PNBP_PASPOR, 'denda_rusak']],
        '0>12' => ['faq' => ['PSP-016'], 'code' => null, 'pnbp' => self::PNBP_PASPOR],
        '0>9' => ['faq' => ['PSP-015'], 'code' => null, 'pnbp' => self::PNBP_PASPOR],
        // Izin Tinggal (Skenario 3.2: 1>1>1..6 = TRF-005..010 + TRF-011; 1>2>1..3 = WNA-001..004).
        '1>1>1' => ['faq' => ['TRF-005', 'TRF-011'], 'code' => null],
        '1>1>2' => ['faq' => ['TRF-006', 'TRF-011'], 'code' => null],
        '1>1>3' => ['faq' => ['TRF-007', 'TRF-011'], 'code' => null],
        '1>1>4' => ['faq' => ['TRF-008', 'TRF-011'], 'code' => null],
        '1>1>5' => ['faq' => ['TRF-009', 'TRF-011'], 'code' => null],
        '1>1>6' => ['faq' => ['TRF-010', 'TRF-011'], 'code' => null],
        '1>2>1' => ['faq' => ['WNA-001', 'WNA-002'], 'code' => 'C6'],
        '1>2>2' => ['faq' => ['WNA-003'], 'code' => 'C6'],
        '1>2>3' => ['faq' => ['WNA-004'], 'code' => 'C6'],
        '1>3' => ['faq' => null, 'code' => null],
    ];

    /** Kode Matriks Eskalasi bila pemohon minta Petugas setelah AI menjawab dari FAQ ini (kode FAQ pertama yang dipakai). */
    public const FAQ_ESCALATION = [
        'PSP-002' => 'A4', 'PSP-011' => 'C1', 'PSP-012' => 'C3',
        'ANK-005' => 'C2', 'ANK-006' => 'C2', 'ANK-007' => 'C2', 'ANK-008' => 'C2', 'ANK-009' => 'C2',
        'LYK-003' => 'A4', 'LYK-004' => 'C4', 'LYK-005' => 'C4', 'LYK-009' => 'A4', 'TRF-001' => 'A4',
        'AMB-004' => 'C5', 'AMB-005' => 'C5', 'AMB-006' => 'C5', 'AMB-007' => 'C5', 'AMB-008' => 'C5',
        'WNA-001' => 'C6', 'WNA-002' => 'C6', 'WNA-003' => 'C6', 'WNA-004' => 'C6',
    ];

    /** Prioritas per kode eskalasi (Matriks Eskalasi Bagian 1). */
    public const PRIORITY = [
        'A1' => 'Rendah', 'A2' => 'Rendah', 'A3' => 'Sedang', 'A4' => 'Rendah',
        'C1' => 'Tinggi', 'C2' => 'Sedang', 'C3' => 'Sedang', 'C4' => 'Tinggi', 'C5' => 'Sedang', 'C6' => 'Tinggi',
    ];

    /** Kategori pengaduan PGD-03 => prioritas tiket (Matriks 5.3). */
    public const COMPLAINT_CATEGORIES = [
        '1' => ['Layanan paspor', 'Sedang'],
        '2' => ['Layanan WNA / izin tinggal', 'Sedang'],
        '3' => ['Pelayanan petugas', 'Tinggi'],
        '4' => ['Lainnya', 'Rendah'],
    ];

    /** Menu utama: sapaan + identitas kantor + status hari ini + pilihan (format Imigrasi Bogor). */
    public static function mainMenu(?string $name = null, string $status = ''): string
    {
        $office = (string) config('kancil.office.name', 'Kantor Imigrasi Kelas I TPI Cilacap');

        return self::greeting($name)."\n\nSelamat Datang , di Layanan Informasi dan Pengaduan {$office}.\n\n"
            .($status !== '' ? $status."\n\n" : '')
            ."Silakan pilih menu di bawah ini:\n\n".self::optionLines('M-00')
            ."\n\nKetik angka pilihan Anda, lalu ikuti petunjuk selanjutnya\n------------\n_Type your selection, then follow the instructions_";
    }

    /** "Selamat Siang, Halo *Nama*" sesuai jam Asia/Jakarta. */
    public static function greeting(?string $name = null, ?CarbonInterface $at = null): string
    {
        $hour = Carbon::instance($at ?? now())->setTimezone('Asia/Jakarta')->hour;

        $part = match (true) {
            $hour >= 4 && $hour < 11 => 'Pagi',
            $hour >= 11 && $hour < 15 => 'Siang',
            $hour >= 15 && $hour < 18 => 'Sore',
            default => 'Malam',
        };

        $name = $name !== null ? trim(preg_replace('/[*_~`]/', '', $name)) : '';

        return "Selamat {$part}, Halo".($name !== '' ? " *{$name}*" : '');
    }

    /** Submenu tanpa judul, persis seperti Bogor: "Silakan pilih topik ..." lalu daftar pilihan. */
    public static function menu(string $code): string
    {
        return "Silakan pilih topik yang ingin Anda ketahui lebih lanjut:\n\n"
            ."Ketik *0* untuk kembali ke menu utama\n"
            .self::optionLines($code);
    }

    public static function optionLines(string $code): string
    {
        return collect(self::MENUS[$code]['options'])
            ->map(fn ($option, $key) => "Ketik *{$key}* {$option[0]}")
            ->implode("\n");
    }

    /**
     * Cek Status Paspor langkah 1: nomor permohonan, dengan daftar tempat permohonan (feedback Imigrasi 20 Nov).
     * Contoh nomor memakai kode kantor Cilacap 1568 (feedback Imigrasi 23 Nov; config kancil.application_number_example).
     */
    public static function statusPrompt(): string
    {
        $places = collect(config('kancil.application_places'))->pluck('label')->implode(' / ');
        $example = (string) config('kancil.application_number_example');

        return "Silakan ketik *Nomor Permohonan* paspor Anda.\nContoh: {$example}\n"
            ."Tempat permohonan: {$places}\n\nKetik *0* untuk kembali ke menu utama.";
    }

    /** Cek Status Paspor langkah 2: pilih tempat permohonan. */
    public static function placePrompt(string $number): string
    {
        $options = collect(config('kancil.application_places'))
            ->map(fn ($place, $key) => "Ketik *{$key}* {$place['label']}")->implode("\n");

        return "Nomor permohonan: *{$number}*\n\nPilih *tempat permohonan* paspor Anda:\n{$options}\n\nKetik *0* untuk kembali ke menu utama.";
    }

    /** Blok PNBP terpisah per komponen (tidak pernah dijumlahkan). @param list<string> $items kunci config kancil.pnbp.items */
    public static function pnbpBlock(array $items): string
    {
        $config = config('kancil.pnbp');
        $lines = collect($items)->map(function (string $key) use ($config) {
            $item = $config['items'][$key] ?? throw new \InvalidArgumentException("Komponen PNBP {$key} tidak dikenal.");

            return "• {$item['label']}: ".self::rupiah((int) $item['amount']);
        });

        return "*PNBP ({$config['legal_basis']}):*\n".$lines->implode("\n");
    }

    public static function rupiah(int $amount): string
    {
        return 'Rp'.number_format($amount, 0, ',', '.');
    }

    /** Lokasi Kami: kantor dan lokasi layanan lain dengan format sama (nama, alamat, peta; config kancil.office). */
    public static function locationText(): string
    {
        $office = config('kancil.office');
        $places = [['name' => $office['name'], 'address' => $office['address'], 'maps' => $office['maps']], ...($office['other_locations'] ?? [])];

        return collect($places)
            ->map(fn (array $place) => "📍 {$place['name']}\n{$place['address']}\n{$place['maps']}")
            ->implode("\n\n");
    }

    /** Jawaban dengan pembuka dan penutup gaya layanan informasi. */
    public static function answer(string $body, bool $english = false): string
    {
        return "*Berikut ini adalah informasi dan solusi yang Anda cari:*\n\n".$body."\n\n".self::answerFooter($english);
    }

    /**
     * Footer setelah jawaban. Feedback Imigrasi 23 Nov: teks Bogor "0 = menu sebelumnya" padahal 0 membawa ke menu utama
     * (menu 2 bertingkat 3, pemohon harus mengulang 2 > 1). Kini 0 = menu utama di semua layar, 9 = submenu tempat jawaban dipilih.
     */
    public static function answerFooter(bool $english = false): string
    {
        // Menu WNA (feedback Imigrasi 23 Nov): versi Inggris di dalam kurung di belakang tiap baris.
        $en = fn (string $text) => $english ? " _({$text})_" : '';

        return self::DIVIDER."\n\nButuh bantuan lebih lanjut?".$en('Need further assistance?')."\n\n"
            .'*Ketik 9* untuk kembali ke menu sebelumnya'.$en('Type 9 to return to the previous menu')."\n"
            .'*Ketik 0* untuk kembali ke menu utama'.$en('Type 0 to return to the main menu')."\n"
            .'*Ketik 1* untuk menghubungi Petugas'.$en('Type 1 to contact an officer')."\n\n"
            .'*Terima kasih.*'.$en('Thank you.');
    }

    /** Menu Pelayanan Izin Tinggal (For Foreigners) dan turunannya: footer jawaban dwibahasa. */
    public static function isForeignerMenu(?string $code): bool
    {
        $path = self::MENUS[$code ?? '']['path'] ?? null;

        return $path !== null && ($path === '1' || str_starts_with($path, '1>'));
    }

    /** Pemohon diteruskan ke Petugas: nomor antrean, posisi, dan pilihan selama menunggu (nomor tiket tidak ditampilkan). */
    public static function handoff(?int $queueNo = null, ?int $position = null): string
    {
        $lines = self::queueLines($queueNo, $position);

        return '🎫 *Permintaan Anda diteruskan ke Petugas*

'.($lines !== '' ? $lines.'

' : '')
            .'Petugas akan membalas di chat ini sesuai urutan antrean.

'.self::QUEUE_OPTIONS;
    }

    /** Balasan cek posisi atau pengingat saat pemohon mengirim pesan selama menunggu. */
    public static function queueStatus(?int $queueNo, ?int $position, bool $handling = false): string
    {
        if ($handling) {
            return 'Permintaan Anda sedang ditangani *Petugas*. Mohon tunggu balasan di chat ini.';
        }

        $lines = self::queueLines($queueNo, $position);

        return '🎫 Anda masih dalam antrean *Petugas*.

'.($lines !== '' ? $lines.'

' : '')
            .'Pesan Anda tetap kami teruskan ke Petugas.

'.self::QUEUE_OPTIONS;
    }

    public static function queueCancelled(): string
    {
        return 'Antrean Anda ke Petugas dibatalkan.';
    }

    public static function ticketResolved(): string
    {
        return 'Permintaan Anda telah diselesaikan oleh Petugas. Terima kasih telah menghubungi *Kantor Imigrasi Kelas I TPI Cilacap*.

'
            .'Ketik *0* untuk kembali ke menu utama.';
    }

    /** Petugas mengalihkan tiket antrean menjadi pengaduan resmi (nomor ADU tidak ditampilkan, feedback user 2). */
    public static function ticketToComplaint(): string
    {
        return "Permintaan Anda telah kami catat sebagai *pengaduan resmi*.\n\n"
            ."Tanggapan Petugas akan dikirim ke chat ini.\n\n"
            .self::MAIN_MENU_FOOTER;
    }

    public static function ticketExpired(): string
    {
        return 'Mohon maaf, permintaan Anda belum dapat dilayani Petugas dan antrean ditutup otomatis.

'
            .'Ketik *0* untuk kembali ke menu utama
Ketik *88* untuk masuk antrean Petugas kembali';
    }

    /** Optional rating prompt after a session ends (once every N sessions, never again after a rating). */
    public static function reviewPrompt(): string
    {
        return "⭐ *Bantu kami meningkatkan layanan*\n\n"
            ."Bagaimana pengalaman Anda menggunakan layanan chat *KANCIL SAPA*?\n"
            ."Ketik angka *1* sampai *5*:\n\n"
            ."*5* = Sangat puas\n"
            ."*4* = Puas\n"
            ."*3* = Cukup\n"
            ."*2* = Kurang puas\n"
            ."*1* = Tidak puas\n\n"
            .'_Penilaian ini opsional._ Ketik *0* untuk melewati.';
    }

    public static function reviewAskComment(int $rating): string
    {
        return 'Terima kasih atas penilaian Anda ('.str_repeat('⭐', max(1, min(5, $rating))).").\n\n"
            ."Silakan tulis ulasan atau saran singkat tentang layanan chat ini (opsional).\n"
            .'Ketik *0* untuk melewati.';
    }

    public static function reviewThanks(): string
    {
        return "Terima kasih, ulasan Anda sudah kami terima dan akan menjadi bahan evaluasi layanan kami. 🙏\n\n"
            .self::MAIN_MENU_FOOTER;
    }

    public static function reviewSkipped(): string
    {
        return 'Baik, terima kasih.';
    }

    private static function queueLines(?int $queueNo, ?int $position): string
    {
        $lines = [];

        if ($queueNo !== null) {
            $lines[] = "Nomor antrean hari ini: *{$queueNo}*";
        }

        if ($position !== null) {
            $lines[] = "Posisi antrean Anda: *ke-{$position}*".($position === 1 ? ' (berikutnya dilayani)' : '');
        }

        return implode('
', $lines);
    }

    /** Footer setelah cek status ADU di luar alur PGD (diketik langsung): hanya menu utama. */
    public const MAIN_MENU_FOOTER = 'Ketik *0* untuk kembali ke menu utama';

    public static function msg(string $id, ?string $fill = null): string
    {
        return match ($id) {
            // Teks Dokumen Skenario 3.2 (Pesan 1-9). Adaptasi menu Bogor: "0" = menu utama (99 tetap diterima), petugas
            // lewat antrean (bot tidak menyebut nomor/email karena pemohon sudah menghubungi nomor resmi kantor).
            'MSG-01' => 'Maaf, pilihan tidak valid. Silakan ketik angka sesuai daftar menu.',
            'MSG-02' => 'Maaf, pilihan masih belum sesuai. Bot ini hanya menerima angka pilihan seperti pada menu.',
            'MSG-03' => "Mohon maaf, bot belum dapat memahami pesan Anda.\n\nKetik *88* untuk menghubungi Petugas\nKetik *0* untuk menu utama",
            'MSG-04' => 'Maaf, bot hanya menerima pesan teks berupa angka pilihan. Silakan ketik angka sesuai menu.',
            'MSG-05' => 'Informasi ini sedang diperbarui. Untuk kepastian, silakan hubungi Petugas.',
            'MSG-06' => 'Sesi sebelumnya telah berakhir. Silakan pilih layanan kembali:',
            'MSG-07' => '_Saat ini di luar jam layanan petugas. Jam layanan: '.($fill ?: 'hari kerja').'. Permintaan Anda tetap tercatat dalam antrean._',
            'MSG-08' => 'Pengaduan dibatalkan. Anda dapat memulai kembali kapan saja.',
            'MSG-09' => 'Sesi sebelumnya telah berakhir, dan pengaduan yang belum dikirim tidak tersimpan. Pilih *3* (Layanan Pengaduan) untuk memulai lagi.',
            'AI-UNKNOWN' => 'Mohon maaf, pertanyaan Anda belum dapat dijawab otomatis.',
            'AI-DISCLAIMER' => '_Informasi umum. Untuk kepastian, silakan hubungi petugas._',
            default => throw new \InvalidArgumentException("Pesan {$id} tidak dikenal."),
        };
    }

    public static function pgd(string $id, array $data = []): string
    {
        return match ($id) {
            'PGD-01' => "*Layanan Pengaduan*\nSilakan pilih menu di bawah ini:\n\n"
                ."Ketik *0* untuk kembali ke menu utama\nKetik *1* Buat pengaduan baru\nKetik *2* Cek status pengaduan",
            'PGD-02' => "Silakan ketik *nama lengkap* Anda.\n\n_Ketik *batal* untuk membatalkan pengaduan._",
            'PGD-03' => "Pilih kategori pengaduan:\n\n".collect(self::COMPLAINT_CATEGORIES)
                ->map(fn ($c, $k) => "Ketik *{$k}* {$c[0]}")->implode("\n")
                ."\n\nKetik *9* untuk kembali ke langkah sebelumnya",
            'PGD-04' => 'Silakan ketik isi pengaduan Anda (kronologi singkat).',
            'PGD-04-SHORT' => 'Isi pengaduan terlalu singkat (minimal '.config('kancil.complaint.min_length').' karakter). Silakan ketik ulang isi pengaduan Anda dengan lebih lengkap.',
            'PGD-05' => "Apakah Anda ingin melampirkan foto atau dokumen?\n\nKetik *1* Ya\nKetik *2* Tidak",
            'PGD-06' => 'Silakan kirim foto atau dokumen (maksimal '.config('kancil.complaint.max_attachments').' berkas). Ketik *selesai* jika sudah.',
            'PGD-06-ACK' => "Berkas ke-{$data['n']} diterima. Kirim berkas lain atau ketik *selesai* jika sudah.",
            'PGD-06-FULL' => 'Batas '.config('kancil.complaint.max_attachments').' berkas sudah tercapai. Ketik *selesai* untuk melanjutkan.',
            'PGD-07' => "*Ringkasan pengaduan Anda*\n\nNama: {$data['name']}\nKategori: {$data['category']}\nIsi: {$data['text']}\nLampiran: "
                .($data['attachments'] > 0 ? "{$data['attachments']} berkas" : 'tidak ada')
                ."\n\nKetik *1* Kirim pengaduan\nKetik *2* Batalkan",
            'PGD-08' => "Terima kasih, pengaduan Anda sudah kami terima.\n\nNomor tiket: *{$data['ticket']}*\n_Status awal tiket: Baru._\n\n"
                ."Untuk cek status, ketik nomor tiket tersebut kapan saja.\n\n"
                .self::MAIN_MENU_FOOTER,
            'PGD-09' => "Silakan ketik nomor tiket Anda.\n\n".self::FOOTER,
            'PGD-10' => "Status pengaduan *{$data['ticket']}*: *{$data['status']}*."
                .($data['response'] ? "\nTanggapan petugas: {$data['response']}" : '')
                ."\n\n".($data['footer'] ?? self::FOOTER),
            // Skenario 3.2 no. 57: nomor milik WhatsApp lain diperlakukan sama dengan tidak ditemukan (tidak membocorkan data).
            'PGD-10-NOTFOUND' => "Nomor tiket tidak ditemukan untuk nomor WhatsApp ini. Pastikan nomor tiket benar (contoh: ADU-202611-0001).\n\n"
                .($data['footer'] ?? self::FOOTER),
            default => throw new \InvalidArgumentException("Pesan {$id} tidak dikenal."),
        };
    }

    /** Label topik untuk petugas dari jalur menu (mis. 0>1>5 => "Persyaratan Paspor › Paspor Hilang"). */
    public static function topicLabel(?string $path): string
    {
        if ($path === null || $path === '') {
            return 'Umum';
        }

        if ($path === 'AI') {
            return 'Pertanyaan bebas (AI)';
        }

        if ($path === '3') {
            return 'Layanan Pengaduan (menu utama)';
        }

        foreach (self::MENUS as $menu) {
            foreach ($menu['options'] as $option) {
                if (str_ends_with($option[1], ':'.$path)) {
                    return ($menu['title'] ? $menu['title'].' › ' : '').$option[0];
                }
            }
        }

        foreach (self::MENUS as $menu) {
            if ($menu['path'] === $path && $menu['title']) {
                return $menu['title'];
            }
        }

        return $path;
    }
}

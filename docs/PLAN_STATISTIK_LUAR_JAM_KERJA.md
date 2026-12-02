# Plan: statistik chat terjawab di luar jam kerja

Branch: `feat/statistik-chat-luar-jam-kerja` (dari `main` @ 6dd73d2). Status: **sudah diimplementasi di branch ini (belum di-commit/PR)**. Dibuat 2026-12-02.

## Keputusan akhir (2 Des)
- Filter periode: harian, mingguan (Senin–Minggu), bulanan (bawaan), tahunan. Seluruh laporan (kartu, FAQ, eskalasi, antrean) mengikuti periode, bukan hanya angka baru. Tautan lama `?bulan=&tahun=` tetap jalan sebagai bulanan.
- Jam kerja dari `BusinessHours`: Senin–Kamis 08.00–16.00, Jumat 08.00–16.30 WIB (prod: `working_hours_end_friday` kosong, jatuh ke bawaan 16.30; sesuai). Libur dari `config/holidays.php` (baru berisi 2026–2027; tahun lain hanya akhir pekan yang dianggap tutup).
- Dihitung menurut waktu jawaban dikirim; otomatis (bot FAQ + AI) dan petugas dipisah; `failed` tidak dihitung.
- Ekspor: sheet Excel "Luar Jam Kerja" dan tabel di PDF. Kartu lain belum ikut diekspor.

## Permintaan
Tim butuh statistik baru: jumlah chat yang terjawab di luar jam kerja, untuk dimasukkan ke laporan.
Pertanyaan ke Zaki: bisa atau tidak, dan apakah perlu bantuan front-end.

**Jawaban singkat: bisa, tidak perlu bantuan front-end.** Laporan dirender Blade (`resources/views/laporan/index.blade.php`) dan data dihitung di `App\Services\MonthlyReport`. Satu kartu baru + satu baris/tabel di ekspor cukup disentuh dari sisi kita. Estimasi: setengah hari termasuk test.

## Kondisi sekarang (hasil baca kode)
- `LaporanController::index` memanggil `MonthlyReport::build($month, $year)`, hasilnya masuk ke view `laporan.index`.
- Kartu statistik yang ada: Total Pertanyaan, Terjawab Otomatis, Dieskalasi ke Petugas, Total Pengaduan.
- `MonthlyReport::automaticAnswers()` = pesan `sender_type = 'ai'` + pesan `bot` yang punya `faq_id`.
- Jam kerja sudah ada logikanya: `App\Services\Bot\BusinessHours::isOpen($at)` (hari kerja, jam buka/tutup, Jumat beda, hari libur dari `config/holidays.php`, zona WIB). Dipakai bot untuk pesan MSG-07.
- Ekspor Excel/PDF (`public/js/laporan.js`) membaca tabel HTML berdasarkan id: `tableFaqLaporan`, `tableEskalasiLaporan`, `tableAntreanLaporan`. Kartu statistik tidak ikut diekspor.
- Waktu pesan ada di `messages.sent_at` (zona app `Asia/Jakarta`).

## Keputusan desain yang perlu dikonfirmasi ke tim
1. **Definisi "terjawab"**. Usul: jawaban yang dikirim saat kantor tutup, diklasifikasi menurut `sent_at` jawabannya. Cocok dengan kartu "Terjawab Otomatis" yang sudah ada dan mudah dijelaskan. Alternatif: klasifikasi menurut waktu pertanyaan pemohon masuk.
2. **Jawaban apa yang dihitung**. Usul: dua angka, otomatis (bot FAQ + AI) dan petugas, plus total. Petugas jarang menjawab di luar jam, jadi angka ini menunjukkan lembur/jawaban manual.
3. **Pesan gagal kirim**. Usul: tidak dihitung (`delivery_status = 'failed'` dikeluarkan), karena pemohon tidak menerima jawabannya. Catatan: ini membuat angka berbeda dari "Terjawab Otomatis" yang sekarang menghitung semua status. Samakan atau beri catatan di laporan.
4. **Perubahan jam kerja di tengah bulan**. `BusinessHours` memakai setelan saat ini, jadi data bulan lalu dihitung dengan jam kerja sekarang. Cukup dicatat sebagai batasan; tidak perlu riwayat setelan.

## Rencana implementasi
1. **Service**: tambah ke `MonthlyReport` method `outsideHoursAnswers(Carbon $start, Carbon $end): array` yang mengembalikan `['otomatis' => n, 'petugas' => n, 'total' => n]`.
   - Ambil `sent_at` jawaban bulan itu (`sender_type` ai/bot-ber-faq untuk otomatis, `petugas` untuk manual, bukan `failed`) dengan `pluck`/`cursor`, lalu saring di PHP dengan `! $this->hours->isOpen($sentAt)`.
   - Disaring di PHP, bukan SQL, karena aturan jam kerja (hari libur nasional, Jumat, setelan DB) tinggal di `BusinessHours`. Volume sebulan kecil; `yearlyChart` sudah memuat semua `sent_at` setahun dengan cara yang sama.
   - Jangan buat logika jam kerja kedua.
2. **`build()`**: tambah kunci `luarJamKerja` ke array hasil.
3. **View** (`laporan/index.blade.php`): tambah kartu "Dijawab di Luar Jam Kerja" di baris kartu statistik, memakai kelas yang sudah ada (`stat-metric-card`). Tambahkan keterangan kecil "otomatis X · petugas Y". Cek tata letak: baris sekarang 4 kartu, jadi 5 kartu mungkin perlu penyesuaian grid CSS (`public/css/...` terkait `stat-metric`). Ini satu-satunya titik yang bisa menyentuh gaya.
4. **Ekspor**: di `public/js/laporan.js` tambah sheet Excel "Ringkasan" (atau baris di sheet yang ada) dan baris di PDF supaya angka masuk laporan. Tabel kecil dengan id baru (`tableRingkasanLaporan`) berisi semua kartu, jadi sekaligus mengisi celah "kartu tidak ikut diekspor". Konfirmasi dulu apakah tim mau semua kartu ikut atau hanya angka baru.
5. **Test** (`tests/Feature/LaporanTest.php`, dan unit test untuk service bila perlu):
   - jawaban Senin 10.00 tidak dihitung; Senin 17.00, Sabtu, dan hari libur nasional dihitung;
   - Jumat 16.15 tidak dihitung (tutup 16.30), Jumat 16.45 dihitung;
   - `failed` tidak dihitung; pesan user/system tidak dihitung;
   - batas bulan (tengah malam akhir/awal bulan, zona WIB);
   - bulan kosong menghasilkan 0 dan halaman tetap terbuka.
6. **Verifikasi**: `php artisan test`, `vendor/bin/pint --test`, lalu cek tampilan `/laporan` di lokal (kartu, ekspor Excel/PDF). Tidak ada migrasi, tidak ada perubahan skema, tidak ada env baru.

## Di luar lingkup
- Riwayat setelan jam kerja per bulan.
- Statistik per jam/per hari (grafik sebaran jam chat). Bisa jadi permintaan lanjutan; datanya sudah bisa diturunkan dari `sent_at` bila nanti diminta.

## File yang disentuh
- `app/Services/MonthlyReport.php`
- `resources/views/laporan/index.blade.php`
- `public/js/laporan.js` (ekspor)
- CSS kartu bila grid perlu disesuaikan
- `tests/Feature/LaporanTest.php`

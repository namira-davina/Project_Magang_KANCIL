// E2E laporan: filter periode (harian/mingguan/bulanan/tahunan) dan statistik jawaban di luar jam kerja.
// Data tetap dari E2eSeeder::seedOutsideHoursAnswers (Maret 2026): Sabtu 7 Mar malam = 3 jawaban (AI, bot FAQ, petugas),
// Senin 9 Mar 10.00 = jam kerja (tidak dihitung), Senin 9 Mar 17.30 = tutup (1 jawaban AI).
import { expect, test } from '@playwright/test';

async function login(page) {
    await page.goto('/laporan');
    if (!page.url().includes('/login')) return;

    await page.locator('#username').fill('admin');
    await page.locator('#password').fill('password');
    await page.locator('button[type="submit"]').click();
    await expect(page).not.toHaveURL(/\/login$/);
}

test.describe.serial('Laporan: jawaban di luar jam kerja + filter periode', () => {
    let shared;
    test.beforeAll(async ({ browser }) => {
        shared = await browser.newPage();
        await login(shared);
    });
    test.afterAll(async () => shared?.close());

    test('bawaan bulanan: filter bulan+tahun tampil, tanggal tersembunyi', async () => {
        const page = shared;
        await page.goto('/laporan');

        await expect(page.locator('#filterPeriode')).toHaveValue('bulanan');
        await expect(page.locator('#groupBulan')).toBeVisible();
        await expect(page.locator('#groupTahun')).toBeVisible();
        await expect(page.locator('#groupTanggal')).toBeHidden();
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Laporan Bulanan');
        await expect(page.locator('#laporanLuarJam')).toBeVisible();
        await expect(page.locator('#tableLuarJamLaporan')).toBeVisible();
    });

    test('ganti periode menyesuaikan kolom filter', async () => {
        const page = shared;
        await page.goto('/laporan');

        await page.locator('#filterPeriode').selectOption('harian');
        await expect(page.locator('#groupTanggal')).toBeVisible();
        await expect(page.locator('#labelTanggal')).toHaveText('TANGGAL:');
        await expect(page.locator('#groupBulan')).toBeHidden();
        await expect(page.locator('#groupTahun')).toBeHidden();

        await page.locator('#filterPeriode').selectOption('mingguan');
        await expect(page.locator('#groupTanggal')).toBeVisible();
        await expect(page.locator('#labelTanggal')).toHaveText('MINGGU YANG MEMUAT:');

        await page.locator('#filterPeriode').selectOption('tahunan');
        await expect(page.locator('#groupTanggal')).toBeHidden();
        await expect(page.locator('#groupBulan')).toBeHidden();
        await expect(page.locator('#groupTahun')).toBeVisible();

        await page.locator('#filterPeriode').selectOption('bulanan');
        await expect(page.locator('#groupBulan')).toBeVisible();
        await expect(page.locator('#groupTahun')).toBeVisible();
    });

    test('harian Sabtu 7 Maret 2026: 3 jawaban di luar jam (2 otomatis, 1 petugas)', async () => {
        const page = shared;
        await page.goto('/laporan');

        await page.locator('#filterPeriode').selectOption('harian');
        await page.locator('#filterTanggal').fill('2026-03-07');
        await page.locator('#btnTampilkanLaporan').click();

        await expect(page).toHaveURL(/periode=harian/);
        await expect(page).toHaveURL(/tanggal=2026-03-07/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Laporan Harian');
        await expect(page.locator('#laporanLuarJam')).toHaveText('3');
        await expect(page.locator('#laporanLuarJamRincian')).toContainText('otomatis 2 · petugas 1');
        await expect(page.locator('#tableLuarJamLaporan tbody tr').nth(2)).toContainText('3');
        // Pilihan tetap tampil setelah muat ulang.
        await expect(page.locator('#filterPeriode')).toHaveValue('harian');
        await expect(page.locator('#filterTanggal')).toHaveValue('2026-03-07');
    });

    test('harian Senin 9 Maret 2026: hanya jawaban 17.30 yang dihitung (10.00 jam kerja)', async () => {
        const page = shared;
        await page.goto('/laporan?periode=harian&tanggal=2026-03-09');

        await expect(page.locator('#laporanLuarJam')).toHaveText('1');
        await expect(page.locator('#laporanLuarJamRincian')).toContainText('otomatis 1 · petugas 0');
    });

    test('mingguan memuat Sabtu dan Senin berikutnya hanya bila satu minggu (Senin–Minggu)', async () => {
        const page = shared;

        // Minggu 2–8 Maret memuat Sabtu 7 Maret saja.
        await page.goto('/laporan?periode=mingguan&tanggal=2026-03-04');
        await expect(page.locator('#laporanLuarJam')).toHaveText('3');
        await expect(page.getByText('2 – 8 Maret 2026').first()).toBeVisible();

        // Minggu 9–15 Maret memuat Senin 9 Maret 17.30 saja.
        await page.goto('/laporan?periode=mingguan&tanggal=2026-03-12');
        await expect(page.locator('#laporanLuarJam')).toHaveText('1');
    });

    test('bulanan Maret 2026 dan tahunan 2026 menjumlahkan semuanya', async () => {
        const page = shared;

        await page.goto('/laporan?periode=bulanan&bulan=3&tahun=2026');
        await expect(page.locator('#laporanLuarJam')).toHaveText('4');
        await expect(page.getByText('Maret 2026').first()).toBeVisible();

        await page.goto('/laporan?periode=tahunan&tahun=2026');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Laporan Tahunan');
        const total = Number(await page.locator('#laporanLuarJam').innerText());
        expect(total).toBeGreaterThanOrEqual(4);
    });

    test('tautan lama bulan+tahun (tanpa periode) tetap bulanan', async () => {
        const page = shared;
        await page.goto('/laporan?bulan=3&tahun=2026');

        await expect(page.locator('#filterPeriode')).toHaveValue('bulanan');
        await expect(page.locator('#laporanLuarJam')).toHaveText('4');
    });

    test('periode tanpa data menampilkan 0 dan halaman tidak error', async () => {
        const page = shared;
        const response = await page.goto('/laporan?periode=harian&tanggal=2026-01-04');

        expect(response.status()).toBe(200);
        await expect(page.locator('#laporanLuarJam')).toHaveText('0');
    });

    test('filter tidak valid ditolak (tidak 500)', async () => {
        const page = shared;
        const response = await page.goto('/laporan?periode=kuartalan');

        expect(response.status()).toBeLessThan(500);
        await expect(page.getByText('Whoops')).toHaveCount(0);
    });

    test('tombol ekspor tersedia dan Excel terunduh dengan nama sesuai periode', async () => {
        const page = shared;
        await page.goto('/laporan?periode=harian&tanggal=2026-03-07');

        await expect(page.locator('#btnExportPDF')).toBeVisible();
        await expect(page.locator('#btnExportExcel')).toBeVisible();

        const download = page.waitForEvent('download');
        await page.locator('#btnExportExcel').click();
        const file = await download;
        expect(file.suggestedFilename()).toBe('Laporan-KANCIL-SAPA-7-Maret-2026.xlsx');
    });

    test('kartu tampil satu baris ke samping (5 kolom) di layar lebar, turun bertahap di layar sempit', async () => {
        const page = shared;
        const rowsAt = async (width) => {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/laporan?periode=bulanan&bulan=3&tahun=2026');
            const boxes = await page.locator('.stat-grid-5 .stat-metric-card').evaluateAll((els) =>
                els.map((el) => {
                    const r = el.getBoundingClientRect();
                    return { x: r.x, y: Math.round(r.y), w: r.width, h: Math.round(r.height) };
                }));
            expect(boxes).toHaveLength(5);
            return boxes;
        };

        for (const width of [1366, 1280, 1920]) {
            const boxes = await rowsAt(width);
            expect(new Set(boxes.map((b) => b.y)).size, `satu baris pada ${width}px`).toBe(1);
            expect(new Set(boxes.map((b) => b.h)).size, `tinggi sama pada ${width}px`).toBe(1);
            for (let i = 1; i < boxes.length; i++) expect(boxes[i].x).toBeGreaterThan(boxes[i - 1].x);
            for (const b of boxes) expect(b.w).toBeGreaterThan(130);
        }

        const medium = await rowsAt(1000);
        expect(new Set(medium.map((b) => b.y)).size, '3 kolom pada 1000px').toBe(2);

        const narrow = await rowsAt(600);
        expect(new Set(narrow.map((b) => b.y)).size, '2 kolom pada 600px').toBe(3);

        await page.setViewportSize({ width: 1280, height: 720 });
    });

    test('nilai kartu sejajar dan persentase tampil', async () => {
        const page = shared;
        await page.setViewportSize({ width: 1366, height: 900 });
        await page.goto('/laporan?periode=bulanan&bulan=3&tahun=2026');

        // Maret 2026: 4 jawaban otomatis + 1 petugas = 5 jawaban; 4 di luar jam; 1 pertanyaan.
        await expect(page.locator('#laporanPersenOtomatis')).toHaveText('80,0%');
        await expect(page.locator('#laporanPersenLuarJam')).toHaveText('80,0%');
        await expect(page.locator('#laporanPersenEskalasi')).toHaveText('0,0%');
        await expect(page.locator('#laporanPersenPengaduan')).toHaveText('0,0%');

        const ys = await page.locator('.stat-grid-5 .stat-metric-value').evaluateAll((els) => els.map((el) => Math.round(el.getBoundingClientRect().y)));
        expect(new Set(ys).size, 'angka kartu sejajar').toBe(1);

        // Periode tanpa data: persen "-" dan bukan NaN.
        await page.goto('/laporan?periode=harian&tanggal=2026-01-04');
        await expect(page.locator('#laporanPersenOtomatis')).toHaveText('-');
        await expect(page.locator('#laporanPersenLuarJam')).toHaveText('-');
        await expect(page.locator('.stat-grid-5')).not.toContainText('NaN');
    });

    test('Excel profesional: 7 sheet, kop, filter, waktu cetak, indikator + persen, gaya header', async () => {
        const page = shared;
        await page.goto('/laporan?periode=bulanan&bulan=3&tahun=2026');

        const download = page.waitForEvent('download');
        await page.locator('#btnExportExcel').click();
        const file = await download;
        expect(file.suggestedFilename()).toBe('Laporan-KANCIL-SAPA-Maret-2026.xlsx');

        const fs = await import('node:fs');
        const base64 = fs.readFileSync(await file.path()).toString('base64');

        const dump = await page.evaluate(async (b64) => {
            const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
            const wb = new ExcelJS.Workbook();
            await wb.xlsx.load(bytes.buffer);
            const sheets = {};
            wb.eachSheet((ws) => {
                const cells = [];
                ws.eachRow((row) => row.eachCell((c) => cells.push({ addr: c.address, v: c.value, fmt: c.numFmt })));
                sheets[ws.name] = {
                    cells,
                    headerFill: ws.getRow(1).getCell(1).fill?.fgColor?.argb,
                    gridlines: ws.views?.[0]?.showGridLines,
                };
            });
            return { names: wb.worksheets.map((w) => w.name), sheets, title: wb.title, creator: wb.creator };
        }, base64);

        expect(dump.names).toEqual(['Ringkasan', 'Luar Jam Kerja', 'Pertanyaan Populer', 'Eskalasi per Kode', 'Pengaduan', 'Antrean Petugas', 'Tren Bulanan']);
        expect(dump.title).toBe('Laporan Bulanan KANCIL SAPA');
        expect(dump.creator).toBe('KANCIL SAPA');

        const values = (name) => dump.sheets[name].cells.map((c) => c.v);
        const text = (name, fn) => values(name).some((v) => typeof v === 'string' && fn(v));
        const ring = values('Ringkasan');

        expect(ring).toContain('LAPORAN BULANAN KANCIL SAPA');
        expect(text('Ringkasan', (v) => v.startsWith('Kantor Imigrasi Kelas I TPI Cilacap') && v.includes('Maret 2026'))).toBe(true);
        expect(text('Ringkasan', (v) => v.startsWith('Dicetak: ') && v.includes('Oleh: Administrator'))).toBe(true);
        expect(ring).toContain('Filter yang diterapkan');
        expect(text('Ringkasan', (v) => v.includes('Jenis periode: Bulanan') && v.includes('Rentang tanggal: 1 Maret 2026 s.d. 31 Maret 2026'))).toBe(true);
        expect(ring).toContain('Dicetak pada');
        expect(text('Ringkasan', (v) => /^\p{L}+, \d{1,2} \p{L}+ 20\d\d, \d\d:\d\d:\d\d WIB$/u.test(v))).toBe(true);
        expect(ring).toContain('Dicetak oleh');
        for (const label of ['Total Pertanyaan', 'Terjawab Otomatis', 'Dieskalasi ke Petugas', 'Dijawab di Luar Jam Kerja', 'Total Pengaduan']) {
            expect(ring).toContain(label);
        }

        // Persentase tersimpan sebagai angka berformat persen (0,8 = 80,0%).
        const cells = dump.sheets.Ringkasan.cells;
        const row = cells.find((c) => c.v === 'Terjawab Otomatis').addr.replace(/\D/g, '');
        const pct = cells.find((c) => c.addr === 'C' + row);
        expect(pct.v).toBeCloseTo(0.8, 5);
        expect(pct.fmt).toBe('0.0%');
        expect(cells.find((c) => c.addr === 'B' + row).v).toBe(4);

        expect(dump.sheets.Ringkasan.headerFill).toBe('FF0B1A30');
        expect(dump.sheets.Ringkasan.gridlines).toBe(false);

        expect(values('Luar Jam Kerja')).toContain('Total dijawab di luar jam kerja');
        expect(values('Luar Jam Kerja')).toContain('Seluruh jawaban terkirim pada periode');
        expect(values('Pertanyaan Populer')).toContain('% dari Total Pertanyaan');
        expect(values('Eskalasi per Kode')).toContain('Total eskalasi (tidak termasuk B0: pengaduan batal/terputus)');
        expect(values('Pengaduan')).toContain('Selesai tepat waktu (sesuai tenggat prioritas)');
        expect(values('Antrean Petugas')).toContain('Rata-rata lama penanganan');
        expect(values('Tren Bulanan')).toEqual(expect.arrayContaining(['Jan', 'Des', 'Total', '% dari Total Tahun']));
    });

    test('PDF profesional: kop, filter, waktu cetak, semua bagian, nomor halaman', async () => {
        const page = shared;
        await page.goto('/laporan?periode=bulanan&bulan=3&tahun=2026');

        const download = page.waitForEvent('download');
        await page.locator('#btnExportPDF').click();
        const file = await download;
        expect(file.suggestedFilename()).toBe('Laporan-KANCIL-SAPA-Maret-2026.pdf');

        const fs = await import('node:fs');
        const raw = fs.readFileSync(await file.path()).toString('latin1');
        expect(raw.startsWith('%PDF')).toBe(true);

        const expected = ['LAPORAN BULANAN', 'Kantor Imigrasi Kelas I TPI Cilacap', 'Filter yang diterapkan', 'Jenis periode: Bulanan', 'Dicetak pada', 'Dicetak oleh',
            'INDIKATOR UTAMA', 'REKAP JAWABAN DI LUAR JAM KERJA', 'PERTANYAAN PALING SERING DITANYAKAN', 'REKAP ESKALASI PER KODE', 'REKAP PENGADUAN',
            'REKAP ANTREAN TIKET PETUGAS', 'TREN PERTANYAAN PER BULAN', 'CATATAN', '80,0%'];
        for (const item of expected) {
            expect(raw, `PDF memuat "${item}"`).toContain(item);
        }

        const pages = (raw.match(/\/Type \/Page\b/g) || []).length;
        expect(pages).toBeGreaterThanOrEqual(2);
        expect(raw).toContain(`Halaman 1 dari ${pages}`);
        expect(raw).toContain(`Halaman ${pages} dari ${pages}`);
        expect(raw).toMatch(/WIB/);
    });
});

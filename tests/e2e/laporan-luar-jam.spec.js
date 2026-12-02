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
});

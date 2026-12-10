// E2E bot rating & review feature: dashboard summary card, "Ulasan Bot" page (list, filters, pagination, settings,
// delete), role access, and the real flow: an officer replies and resolves a ticket on the 3rd session -> the bot sends the
// rating prompt -> the applicant answers through the real bot engine (`kancil:simulasi`) -> the review is listed.
// Seed data: E2eSeeder::seedBotReviews (17 rated reviews, average 4,1; 2 unanswered prompts).
import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { E2E_ENV } from './env.js';

const env = { ...process.env, ...E2E_ENV };

function artisan(...args) {
    return execFileSync('php', ['artisan', ...args], { env }).toString();
}

async function login(page, username, password) {
    await page.goto('/login');
    await page.locator('#username').fill(username);
    await page.locator('#password').fill(password);
    await page.locator('button[type="submit"]').click();
    await expect(page).not.toHaveURL(/\/login$/);
}

test.describe.serial('Ulasan Bot', () => {
    let page;

    test.beforeAll(async ({ browser }) => {
        page = await browser.newPage();
        await login(page, 'admin', 'password');
    });
    test.afterAll(async () => page?.close());

    test('dashboard shows the review summary card and links to the Ulasan Bot page', async () => {
        await page.goto('/admin/dashboard');
        const card = page.locator('#dashboardUlasan');

        await expect(card).toContainText('Ulasan Pengguna Bot');
        await expect(card.getByTestId('dashboard-rating-average')).toContainText('4,1');
        await expect(card.getByTestId('dashboard-rating-total')).toContainText('17 ulasan');
        await expect(card.getByTestId('dashboard-rating-total')).toContainText('89,5% merespons ajakan'); // 17 of 19 prompts
        await expect(card.locator('[data-star="5"]')).toHaveText('8');
        await expect(card.locator('[data-star="1"]')).toHaveText('1');
        await expect(card.locator('.dashboard-ulasan-quote').first()).toContainText('Sangat membantu, terima kasih');

        await card.getByRole('link', { name: 'Lihat Semua Ulasan →' }).click();
        await expect(page).toHaveURL(/\/ulasan$/);
        await expect(page.locator('h1')).toHaveText('Ulasan Bot');
        await expect(page.locator('.sidebar .menu-item.active')).toContainText('Ulasan Bot');
    });

    test('page shows statistics, rated reviews only, and paginates 15 per page', async () => {
        await page.goto('/ulasan');

        await expect(page.locator('#ulasanRataRata')).toContainText('4,1');
        await expect(page.locator('#ulasanTotal')).toHaveText('17');
        await expect(page.locator('#ulasanRespons')).toHaveText('89,5%');
        await expect(page.locator('#ulasanPuas')).toHaveText('76,5%'); // 13 of 17 gave 4-5 stars
        await expect(page.locator('#ulasanTable tbody tr')).toHaveCount(15);
        await expect(page.getByText('Halaman 1 dari 2')).toBeVisible();

        await page.getByRole('link', { name: 'Berikutnya ›' }).click();
        await expect(page).toHaveURL(/page=2/);
        await expect(page.locator('#ulasanTable tbody tr')).toHaveCount(2);
    });

    test('filters by rating, search text and status, and resets', async () => {
        await page.goto('/ulasan');
        const filter = page.locator('#ulasanFilter');

        await filter.locator('select[name="rating"]').selectOption('1');
        await filter.getByRole('button', { name: 'Terapkan' }).click();
        await expect(page).toHaveURL(/rating=1/);
        await expect(page.locator('#ulasanTable tbody tr')).toHaveCount(1);
        await expect(page.locator('#ulasanTable tbody tr')).toContainText('Menunya membingungkan');

        await filter.locator('select[name="rating"]').selectOption('');
        await filter.locator('input[name="q"]').fill('cepat dan jelas');
        await filter.getByRole('button', { name: 'Terapkan' }).click();
        await expect(page.locator('#ulasanTable tbody tr')).toHaveCount(1);
        await expect(page.locator('#ulasanTable tbody tr')).toContainText('Jawaban bot cepat dan jelas');

        await filter.locator('input[name="q"]').fill('');
        await filter.locator('select[name="status"]').selectOption('Diabaikan');
        await filter.getByRole('button', { name: 'Terapkan' }).click();
        await expect(page.locator('#ulasanTable tbody tr')).toHaveCount(1);
        await expect(page.locator('#ulasanTable tbody tr')).toContainText('Diabaikan');

        await filter.getByRole('link', { name: 'Reset' }).click();
        await expect(page).toHaveURL(/\/ulasan$/);
        await expect(page.locator('#ulasanTable tbody tr')).toHaveCount(15);
    });

    test('admin changes the prompt settings and sees validation errors', async () => {
        await page.goto('/ulasan');
        const settings = page.locator('#ulasanPengaturan');

        await settings.locator('#ulasanAktif').uncheck();
        await settings.locator('#ulasanFrekuensi').fill('4');
        await settings.locator('#ulasanBatasJam').fill('12');
        await settings.getByRole('button', { name: 'Simpan Pengaturan' }).click();

        await expect(page.getByTestId('ulasan-flash')).toHaveText('Pengaturan ulasan bot disimpan.');
        await expect(settings.getByTestId('ulasan-status-fitur')).toHaveText('Nonaktif');
        await expect(settings.locator('#ulasanFrekuensi')).toHaveValue('4');
        await expect(settings.locator('#ulasanBatasJam')).toHaveValue('12');

        // Server-side validation (bypass the browser min/max check).
        await settings.locator('#ulasanFrekuensi').evaluate((el) => el.removeAttribute('max'));
        await settings.locator('#ulasanFrekuensi').fill('50');
        await settings.getByRole('button', { name: 'Simpan Pengaturan' }).click();
        await expect(page.getByTestId('ulasan-errors')).toContainText('Frekuensi ajakan harus 1 sampai 20 sesi.');

        // Restore the defaults used by the next test (enabled, every 3 sessions, 24 hours).
        await settings.locator('#ulasanAktif').check();
        await settings.locator('#ulasanFrekuensi').fill('3');
        await settings.locator('#ulasanBatasJam').fill('24');
        await settings.getByRole('button', { name: 'Simpan Pengaturan' }).click();
        await expect(settings.getByTestId('ulasan-status-fitur')).toHaveText('Aktif');
    });

    test('resolving the 3rd session ticket sends the prompt and the applicant answer appears on the page', async () => {
        const number = '6280000000081';
        // Applicant asks a question, then asks for an officer (88) through the real bot engine.
        artisan('kancil:simulasi', 'Halo', `--nomor=${number}`, '--reset');
        artisan('kancil:simulasi', 'ulasan e2e pertanyaan antrean', `--nomor=${number}`);
        artisan('kancil:simulasi', '88', `--nomor=${number}`);
        // Two earlier sessions already ended: this ticket ends the 3rd one.
        artisan('tinker', `--execute=App\\Models\\Conversation::where('wa_chat_id', 'simulasi:${number}')->first()->forceFill(['review_sessions' => 2])->save();`);

        await page.goto('/antrean');
        let row = page.locator('#antreanTableBody tr', { hasText: 'ulasan e2e pertanyaan antrean' });
        await expect(row).toHaveCount(1);
        const chatUrl = await row.getByRole('link', { name: 'Buka Chat' }).getAttribute('href');

        // The officer actually serves the applicant (only served tickets count towards the prompt).
        await page.goto(chatUrl);
        await page.locator('#chatReplyInput').fill('Baik, paspor Anda bisa diambil besok di loket 2.');
        await page.locator('#sendMessageButton').click();
        await expect(page.locator('.chat-bubble-content.official', { hasText: 'bisa diambil besok di loket 2' })).toHaveCount(1);

        await page.goto('/antrean');
        row = page.locator('#antreanTableBody tr', { hasText: 'ulasan e2e pertanyaan antrean' });
        page.once('dialog', (dialog) => dialog.accept());
        await row.getByRole('button', { name: 'Selesaikan' }).click();
        await expect(page.locator('#antreanTableBody tr', { hasText: 'ulasan e2e pertanyaan antrean' })
            .getByRole('button', { name: 'Selesaikan' })).toHaveCount(0);

        // Closing message followed by the optional rating prompt.
        await page.goto(chatUrl);
        const messages = page.locator('#chatMessages');
        await expect(messages).toContainText('Permintaan Anda telah diselesaikan oleh Petugas');
        await expect(messages).toContainText('Bantu kami meningkatkan layanan');
        await expect(messages).toContainText('Penilaian ini opsional.');

        // Applicant answers on "WhatsApp" (bot engine via simulation).
        expect(artisan('kancil:simulasi', '5', `--nomor=${number}`)).toContain('RATING-5');
        expect(artisan('kancil:simulasi', 'Layanan chat E2E sangat membantu', `--nomor=${number}`)).toContain('RATING-KOMENTAR');

        await page.goto('/ulasan?q=Layanan+chat+E2E');
        const review = page.locator('#ulasanTable tbody tr');
        await expect(review).toHaveCount(1);
        await expect(review).toContainText('Layanan chat E2E sangat membantu');
        await expect(review).toContainText('Tiket selesai');
        await expect(review).toContainText(/LYN-\d{8}-\d{3}/);
        await expect(review).toContainText('Selesai');
        await expect(review.locator('.rating-stars .is-on')).toHaveCount(5);
        await expect(page.locator('#ulasanTotal')).toHaveText('18');

        // Already rated: never asked again, even on the next 3 resolved sessions.
        expect(artisan('kancil:simulasi', '0', `--nomor=${number}`)).toContain('M-00');
    });

    test('admin deletes a review after confirming', async () => {
        await page.goto('/ulasan?q=Informasinya+kurang+lengkap');
        await expect(page.locator('#ulasanTable tbody tr')).toHaveCount(1);

        page.once('dialog', (dialog) => dialog.accept());
        await page.locator('#ulasanTable tbody tr').getByRole('button', { name: /Hapus ulasan/ }).click();

        await expect(page.getByTestId('ulasan-flash')).toHaveText('Ulasan dihapus.');
        await expect(page.locator('#ulasanTable tbody tr')).toContainText('Belum ada ulasan sesuai filter.');
        await page.goto('/ulasan');
        await expect(page.locator('#ulasanTotal')).toHaveText('17');
    });

    test('pimpinan can view without managing; petugas has no access', async ({ browser }) => {
        artisan('kancil:buat-user', 'pimpinan-e2e', '--role=pimpinan', '--name=Pimpinan E2E', '--password=password123');
        artisan('kancil:buat-user', 'petugas-e2e', '--role=petugas', '--name=Petugas E2E', '--password=password123');

        const leader = await browser.newPage();
        await login(leader, 'pimpinan-e2e', 'password123');
        await leader.goto('/ulasan');
        await expect(leader.locator('h1')).toHaveText('Ulasan Bot');
        await expect(leader.locator('#ulasanTable tbody tr').first()).toBeVisible();
        await expect(leader.getByRole('button', { name: 'Simpan Pengaturan' })).toHaveCount(0);
        await expect(leader.getByRole('button', { name: /Hapus ulasan/ })).toHaveCount(0);
        await expect(leader.locator('#ulasanPengaturan')).toContainText('Muncul tiap 3 sesi berakhir');
        await leader.close();

        const officer = await browser.newPage();
        await login(officer, 'petugas-e2e', 'password123');
        await officer.goto('/admin/dashboard');
        await expect(officer.locator('#dashboardUlasan')).toContainText('Ulasan Pengguna Bot');
        await expect(officer.getByRole('link', { name: 'Lihat Semua Ulasan →' })).toHaveCount(0);
        await expect(officer.locator('.sidebar')).not.toContainText('Ulasan Bot');
        const response = await officer.goto('/ulasan');
        expect(response.status()).toBe(403);
        await officer.close();
    });
});

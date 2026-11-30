// E2E lampiran di menu Percakapan (permintaan Imigrasi 30 Nov): petugas melampirkan gambar/PDF dari dashboard,
// pratinjau sebelum kirim, validasi jenis berkas, thumbnail + lightbox, kartu PDF dengan Buka/Unduh.
// Kanal "simulasi" (global-setup.js): berkas disimpan, tidak dikirim ke WhatsApp.
import { expect, test } from '@playwright/test';

const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');
const PDF = Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n');

test.describe.serial('Lampiran percakapan', () => {
    let page;

    test.beforeAll(async ({ browser }) => {
        page = await browser.newPage();
        await page.goto('/login');
        await page.locator('#username').fill('admin');
        await page.locator('#password').fill('password');
        await page.locator('button[type="submit"]').click();
        await expect(page).not.toHaveURL(/\/login$/);

        await page.goto('/percakapan');
        await page.locator('#conversationSearch').fill('0075');
        await page.locator('.chat-thread-item:visible').first().click();
        await expect(page.locator('#chatMessages')).toContainText('Halo');
    });
    test.afterAll(async () => page?.close());

    test('jenis berkas tidak didukung ditolak sebelum diunggah', async () => {
        await page.locator('#attachInput').setInputFiles({ name: 'program.exe', mimeType: 'application/x-msdownload', buffer: Buffer.from('MZ') });

        await expect(page.locator('#attachError')).toBeVisible();
        await expect(page.locator('#attachError')).toContainText('Jenis berkas tidak didukung');
        await expect(page.locator('#attachChip')).toBeHidden();
    });

    test('kirim gambar dengan keterangan: pratinjau, thumbnail, lightbox', async () => {
        await page.locator('#attachInput').setInputFiles({ name: 'contoh-pas-foto.png', mimeType: 'image/png', buffer: PNG });

        await expect(page.locator('#attachChip')).toBeVisible();
        await expect(page.locator('#attachChipName')).toHaveText('contoh-pas-foto.png');
        await expect(page.locator('#attachError')).toBeHidden();

        await page.locator('#chatReplyInput').fill('Contoh pas foto latar putih');
        await page.locator('#sendMessageButton').click();

        await expect(page.locator('#attachChip')).toBeHidden();
        const bubble = page.locator('.chat-bubble-content.official', { hasText: 'Contoh pas foto latar putih' });
        await expect(bubble).toHaveCount(1);
        const thumb = bubble.locator('.chat-media-thumb img');
        await expect(thumb).toBeVisible();
        await expect.poll(() => thumb.evaluate(img => img.naturalWidth)).toBeGreaterThan(0);

        await bubble.locator('.chat-media-thumb').click();
        await expect(page.locator('#mediaLightbox')).toBeVisible();
        await expect(page.locator('#mediaLightboxDownload')).toHaveAttribute('href', /\/lampiran\/\d+\?unduh=1$/);
        await page.locator('#mediaLightboxClose').click();
        await expect(page.locator('#mediaLightbox')).toBeHidden();

        // Ambil alih otomatis seperti membalas teks.
        await expect(page.locator('#chatModeBadge')).toHaveText('Sedang Ditangani');
    });

    test('kirim PDF tanpa keterangan: kartu berkas dengan Buka dan Unduh', async () => {
        await page.locator('#attachInput').setInputFiles({ name: 'Formulir Permohonan.pdf', mimeType: 'application/pdf', buffer: PDF });
        await page.locator('#sendMessageButton').click();

        const card = page.locator('.chat-bubble-content.official .chat-file-card', { hasText: 'Formulir Permohonan.pdf' });
        await expect(card).toHaveCount(1);
        await expect(card.getByRole('link', { name: 'Buka' })).toHaveAttribute('href', /\/lampiran\/\d+$/);
        const download = card.getByRole('link', { name: 'Unduh' });

        const [file] = await Promise.all([page.waitForEvent('download'), download.click()]);
        expect(file.suggestedFilename()).toBe('Formulir Permohonan.pdf');
    });

    test('PDF dibuka inline dengan header aman, tamu diarahkan ke login', async ({ browser }) => {
        const href = await page.locator('.chat-file-card').getByRole('link', { name: 'Buka' }).last().getAttribute('href');
        const response = await page.request.get(href);
        expect(response.status()).toBe(200);
        expect(response.headers()['content-type']).toBe('application/pdf');
        expect(response.headers()['content-disposition']).toMatch(/^inline/);
        expect(response.headers()['x-content-type-options']).toBe('nosniff');

        const guest = await browser.newContext();
        const guestResponse = await guest.request.get(href, { maxRedirects: 0 });
        expect(guestResponse.status()).toBe(302);
        await guest.close();
    });
});

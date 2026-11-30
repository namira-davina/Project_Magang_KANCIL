<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Services\BalesOtomatis\WebhookData;
use App\Services\Whatsapp\WhatsappMessenger;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\Concerns\BotHelpers;
use Tests\Concerns\CreatesData;
use Tests\Concerns\MediaFixtures;
use Tests\TestCase;

/**
 * Lampiran masuk: penyimpanan tahan gagal, media dari HP kantor, tampilan inline/unduh yang aman, data kartu di UI.
 */
class MediaAttachmentTest extends TestCase
{
    use BotHelpers, CreatesData, MediaFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atOfficeHours();
        $this->configureIntegration();
        $this->fakeApis();
        Storage::fake('media');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function storedMessage(string $type, string $path, string $content, array $attributes = []): Message
    {
        Storage::disk('media')->put($path, $content);

        return ($this->chat ?? $this->startChat())->messages()->create(array_merge([
            'sender_type' => 'user', 'message_type' => $type, 'attachment_path' => $path, 'sent_at' => now(),
        ], $attributes));
    }

    // ------------------------------------------------------------ penyimpanan

    public function test_incoming_image_stores_detected_metadata(): void
    {
        $this->postWebhook($this->incomingPayload([
            'message_body' => 'Ini fotonya', 'has_media' => true, 'media_mime' => 'image/png', 'media_name' => 'pas foto.png',
            'media_body' => base64_encode($this->pngBytes()),
        ]))->assertOk();

        $media = Message::where('sender_type', 'user')->sole();
        $this->assertSame('image', $media->message_type);
        $this->assertSame('image/png', $media->attachment_mime);
        $this->assertSame(strlen($this->pngBytes()), $media->attachment_size);
        $this->assertSame('pas foto.png', $media->attachment_name);
        $this->assertSame($this->pngBytes(), Storage::disk('media')->get($media->attachment_path));
    }

    public function test_incoming_media_write_failure_keeps_message_without_path(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->andThrow(new RuntimeException('disk penuh'));
        Storage::set('media', $disk);

        $this->postWebhook($this->incomingPayload(['message_body' => 'Halo']));
        $this->postWebhook($this->incomingPayload([
            'message_body' => null, 'has_media' => true, 'media_mime' => 'image/png', 'media_body' => base64_encode($this->pngBytes()),
        ]))->assertOk();

        $media = Message::where('sender_type', 'user')->where('message_type', 'image')->sole();
        $this->assertNull($media->attachment_path);
        $this->assertSame('gagal_tulis', $media->meta['media_error']);
        $this->assertStringContainsString('hanya menerima pesan teks', Message::where('sender_type', 'bot')->latest('id')->value('message_text'), 'Bot tetap membalas.');
    }

    public function test_outgoing_chat_media_from_office_phone_is_stored(): void
    {
        $this->startChat();

        $this->postWebhook($this->incomingPayload([
            'message_body' => 'Contoh pas foto', 'has_media' => true, 'media_mime' => 'image/jpeg',
            'media_body' => base64_encode($this->jpegBytes()),
        ], 'outgoing_chat'))->assertOk();

        $message = Message::sole();
        $this->assertSame('petugas', $message->sender_type);
        $this->assertSame('image', $message->message_type);
        $this->assertStringStartsWith('wa-media/', $message->attachment_path);
        $this->assertSame('image/jpeg', $message->attachment_mime);
        Storage::disk('media')->assertExists($message->attachment_path);
    }

    public function test_media_name_is_sanitized(): void
    {
        $this->assertSame('passwd', WhatsappMessenger::safeName('../../etc/passwd'));
        $this->assertSame('ab.pdf', WhatsappMessenger::safeName("a\x00\x1Fb.pdf"));
        $this->assertSame('scriptx.pdf', WhatsappMessenger::safeName('<script>x.pdf'));
        $this->assertNull(WhatsappMessenger::safeName('...'));
        $this->assertSame(120, mb_strlen(WhatsappMessenger::safeName(str_repeat('a', 300).'.pdf')));

        $stored = app(WhatsappMessenger::class)->storeMedia($this->startChat(), new WebhookData([
            'media_body' => base64_encode($this->pdfBytes()), 'media_mime' => 'application/pdf', 'media_name' => '../rahasia/bukti.pdf',
        ]));
        $this->assertSame('bukti.pdf', $stored['attachment_name']);
        $this->assertMatchesRegularExpression('#^wa-media/\d+/[0-9a-f-]{36}\.pdf$#', $stored['attachment_path']);
    }

    // ------------------------------------------------------------ lihat / unduh

    public function test_image_attachment_is_served_inline_with_safe_headers(): void
    {
        $this->actingAsAdmin();
        $message = $this->storedMessage('image', 'wa-media/1/a.jpg', $this->jpegBytes());

        $response = $this->get(route('lampiran', $message))->assertOk();

        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
    }

    public function test_pdf_inline_and_forced_download_with_param(): void
    {
        $this->actingAsAdmin();
        $message = $this->storedMessage('document', 'wa-media/1/b.pdf', $this->pdfBytes(), ['attachment_name' => 'Formulir.pdf']);

        $inline = $this->get(route('lampiran', $message))->assertOk();
        $this->assertSame('application/pdf', $inline->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $inline->headers->get('Content-Disposition'));

        $this->get(route('lampiran', [$message, 'unduh' => 1]))->assertOk()->assertDownload('Formulir.pdf');
    }

    public function test_svg_html_and_office_files_are_never_inline(): void
    {
        $this->actingAsAdmin();
        $svg = $this->storedMessage('image', 'wa-media/1/x.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>', ['attachment_mime' => 'image/svg+xml']);
        $html = $this->storedMessage('image', 'wa-media/1/y.jpg', '<html><script>alert(1)</script></html>', ['attachment_mime' => 'image/jpeg']);
        $doc = $this->storedMessage('document', 'wa-media/1/z.docx', 'PK'.str_repeat("\0", 30));

        foreach ([$svg, $html, $doc] as $message) {
            $response = $this->get(route('lampiran', $message))->assertOk();
            $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'), $message->attachment_path);
            $this->assertNotSame('image/svg+xml', $response->headers->get('Content-Type'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        }
    }

    public function test_messages_json_includes_attachment_card_data(): void
    {
        $this->actingAsAdmin();
        $photo = $this->storedMessage('image', 'wa-media/1/a.jpg', $this->jpegBytes(), ['attachment_mime' => 'image/jpeg', 'attachment_size' => 1234, 'message_text' => 'Ini fotonya']);
        $this->storedMessage('document', 'wa-media/1/b.pdf', $this->pdfBytes(), ['attachment_mime' => 'application/pdf', 'attachment_name' => 'Bukti.pdf', 'sent_at' => now()->addSecond()]);
        $this->chat->messages()->create(['sender_type' => 'petugas', 'message_type' => 'image', 'meta' => ['media_mime' => 'image/jpeg'], 'sent_at' => now()->addSeconds(2)]);
        $this->chat->messages()->create(['sender_type' => 'user', 'message_type' => 'audio', 'attachment_path' => 'wa-media/1/c.ogg', 'attachment_mime' => 'audio/ogg', 'sent_at' => now()->addSeconds(3)]);
        $this->chat->messages()->create(['sender_type' => 'user', 'message_text' => 'teks', 'sent_at' => now()->addSeconds(4)]);

        $messages = $this->getJson(route('percakapan.pesan', $this->chat))->assertOk()->json('messages');

        $this->assertSame([
            'url' => route('lampiran', $photo), 'download_url' => route('lampiran', [$photo, 'unduh' => 1]),
            'kind' => 'image', 'name' => null, 'size' => 1234, 'available' => true,
        ], $messages[0]['attachment']);
        $this->assertSame('Ini fotonya', $messages[0]['caption']);
        $this->assertSame(['pdf', 'Bukti.pdf'], [$messages[1]['attachment']['kind'], $messages[1]['attachment']['name']]);
        $this->assertFalse($messages[2]['attachment']['available'], 'Media lama dari HP kantor tanpa berkas.');
        $this->assertNull($messages[2]['attachment']['url']);
        $this->assertSame('[Foto]', $messages[2]['text']);
        $this->assertSame('audio', $messages[3]['attachment']['kind']);
        $this->assertNull($messages[4]['attachment']);
    }

    public function test_thread_preview_labels_media_without_caption(): void
    {
        $this->actingAsAdmin();
        $this->startChat(['last_message_at' => now()]);
        $this->chat->messages()->create(['sender_type' => 'user', 'message_type' => 'image', 'sent_at' => now()]);

        $this->getJson(route('percakapan.data'))->assertOk()->assertJsonPath('threads.0.preview', '[Foto]');
    }

    public function test_storage_serve_route_is_disabled(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('wa-media/1/rahasia.jpg', 'x');

        $this->assertFalse(config('filesystems.disks.local.serve'));
        $this->assertFalse(config('filesystems.disks.media.serve'));
        $this->get('/storage/wa-media/1/rahasia.jpg')->assertNotFound();
    }
}

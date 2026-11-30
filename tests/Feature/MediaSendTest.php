<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappMessage;
use App\Models\Message;
use App\Services\BalesOtomatis\BalesOtomatisClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\BotHelpers;
use Tests\Concerns\CreatesData;
use Tests\Concerns\MediaFixtures;
use Tests\TestCase;

/**
 * Petugas mengirim gambar/dokumen dari dashboard ke WhatsApp: validasi isi, kirim lewat URL bertanda tangan,
 * route gateway yang sempit, dan echo outgoing_chat yang tidak menggandakan pesan.
 */
class MediaSendTest extends TestCase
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

    private function send(UploadedFile $file, ?string $caption = null)
    {
        return $this->post(route('percakapan.lampiran', $this->chat), array_filter(['berkas' => $file, 'keterangan' => $caption]), ['Accept' => 'application/json']);
    }

    /** @return list<array{url: string, data: array}> */
    private function gatewayRequests(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'api.balesotomatis.co.id'))
            ->map(fn (Request $r) => ['url' => $r->url(), 'data' => $r->data()])
            ->values()->all();
    }

    // ------------------------------------------------------------ kirim

    public function test_officer_sends_image_as_photo(): void
    {
        $officer = $this->actingAsAdmin(['name' => 'Agus']);
        $this->startChat();

        $response = $this->send($this->realUpload('Contoh Pas Foto.png', $this->pngBytes()), 'Contoh pas foto latar putih')
            ->assertCreated()
            ->assertJsonPath('message.attachment.kind', 'image')
            ->assertJsonPath('message.caption', 'Contoh pas foto latar putih')
            ->assertJsonPath('conversation.mode', 'HUMAN_HANDLING');

        $message = Message::sole();
        $this->assertSame('petugas', $message->sender_type);
        $this->assertSame($officer->id, $message->sender_user_id);
        $this->assertSame('image', $message->message_type);
        $this->assertSame('image/png', $message->attachment_mime);
        $this->assertSame('Contoh Pas Foto.png', $message->attachment_name);
        $this->assertMatchesRegularExpression('#^wa-outbox/\d+/[0-9a-f-]{36}\.png$#', $message->attachment_path);
        $this->assertSame('sent', $message->delivery_status);
        Storage::disk('media')->assertExists($message->attachment_path);

        [$request] = $this->gatewayRequests();
        $this->assertStringEndsWith('/send_personal_message', $request['url']);
        $this->assertSame('6281234567890', $request['data']['phone_no']);
        $this->assertSame('Contoh pas foto latar putih', $request['data']['message']);
        $this->assertSame(1, $request['data']['send_as_caption']);
        $this->assertSame($message->client_uuid, $request['data']['message_uuid']);
        $this->assertStringContainsString("/media/wa/{$message->id}/Contoh%20Pas%20Foto.png?expires=", $request['data']['image_url']);
        $this->assertStringContainsString('signature=', $request['data']['image_url']);

        $this->assertSame($officer->id, $this->chat->fresh()->assigned_to);
        $this->assertTrue($this->chat->fresh()->bot_paused_until->isFuture());
        $this->assertNotNull($response->json('message.id'));
    }

    public function test_officer_sends_pdf_as_file_without_caption(): void
    {
        $this->actingAsAdmin(['role' => 'petugas']);
        $this->startChat();

        $this->send($this->realUpload('Formulir Permohonan.pdf', $this->pdfBytes()))->assertCreated();

        $message = Message::sole();
        $this->assertSame('document', $message->message_type);
        $this->assertNull($message->message_text);

        [$request] = $this->gatewayRequests();
        $this->assertStringEndsWith('/send_personal_file', $request['url']);
        $this->assertStringContainsString('/Formulir%20Permohonan.pdf?', $request['data']['file_url']);
        $this->assertArrayNotHasKey('message', $request['data']);
    }

    public function test_original_file_name_is_kept_in_gateway_url_and_download(): void
    {
        $this->actingAsAdmin(['role' => 'petugas']);
        $this->startChat();

        $this->send($this->realUpload('Surat Edaran Final (2).PDF', $this->pdfBytes()))->assertCreated();

        $message = Message::sole();
        $this->assertSame('Surat Edaran Final (2).PDF', $message->attachment_name);

        [$request] = $this->gatewayRequests();
        $url = $request['data']['file_url'];
        $this->assertStringContainsString('/Surat%20Edaran%20Final%20%282%29.PDF?', $url);

        $response = $this->get($url)->assertOk();
        $this->assertStringContainsString('Surat Edaran Final (2).PDF', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_rejects_disallowed_type_by_content_not_extension(): void
    {
        $this->actingAsAdmin();
        $this->startChat();

        $this->send($this->realUpload('foto.jpg', '<html><script>alert(1)</script></html>'))
            ->assertUnprocessable()->assertJsonValidationErrors(['berkas' => 'Jenis berkas tidak didukung']);
        $this->send($this->realUpload('virus.exe', "MZ\x90\x00".str_repeat("\0", 60)))->assertUnprocessable();
        $this->send($this->realUpload('gambar.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'))->assertUnprocessable();
        $this->send($this->realUpload('bukti.jpg', $this->pdfBytes()))->assertUnprocessable(); // isi PDF berekstensi jpg

        $this->assertSame(0, Message::count());
        $this->assertSame([], Storage::disk('media')->allFiles());
        $this->assertSame([], $this->gatewayRequests());
    }

    public function test_rejects_oversized_image_and_document(): void
    {
        $this->actingAsAdmin();
        $this->startChat();

        $this->send($this->realUpload('besar.png', $this->pngBytes().str_repeat("\0", 5 * 1024 * 1024)))
            ->assertUnprocessable()->assertJsonValidationErrors(['berkas' => 'Ukuran gambar maksimal 5 MB.']);
        $this->send(UploadedFile::fake()->create('besar.pdf', 10 * 1024 + 1, 'application/pdf'))
            ->assertUnprocessable()->assertJsonValidationErrors(['berkas' => 'Ukuran berkas maksimal 10 MB.']);
        $this->send(UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), str_repeat('a', 1025))
            ->assertUnprocessable()->assertJsonValidationErrors(['keterangan']);

        $this->assertSame(0, Message::count());
    }

    public function test_pimpinan_cannot_send_and_guest_is_redirected(): void
    {
        $this->startChat();

        $this->post(route('percakapan.lampiran', $this->chat), ['berkas' => UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')])
            ->assertRedirect('/login');

        $this->actingAsAdmin(['role' => 'pimpinan']);
        $this->send(UploadedFile::fake()->create('a.pdf', 1, 'application/pdf'))->assertForbidden();

        $this->assertSame(0, Message::count());
    }

    public function test_waba_channel_is_rejected(): void
    {
        config(['balesotomatis.channel' => 'waba', 'balesotomatis.licenses_key' => 'LIC']);
        $this->actingAsAdmin();
        $this->startChat();

        $this->send($this->realUpload('a.pdf', $this->pdfBytes()))
            ->assertUnprocessable()->assertJsonValidationErrors(['berkas' => 'WABA']);
        $this->assertSame(0, Message::count());
    }

    public function test_simulation_channel_is_saved_without_sending(): void
    {
        $this->actingAsAdmin();
        $this->startChat(['channel' => 'simulasi']);

        $this->send($this->realUpload('a.pdf', $this->pdfBytes()))->assertCreated();

        $this->assertNull(Message::sole()->delivery_status);
        $this->assertSame([], $this->gatewayRequests());
    }

    public function test_lid_contact_is_saved_as_failed(): void
    {
        $this->actingAsAdmin();
        $this->startChat(['wa_chat_id' => '1@lid', 'whatsapp_number' => null]);

        $this->send($this->realUpload('a.pdf', $this->pdfBytes()))->assertCreated();

        $this->assertSame('failed', Message::sole()->delivery_status);
    }

    public function test_gateway_error_retries_then_fails_with_reason(): void
    {
        $this->refakeHttp(['*' => Http::sequence()
            ->push(['code' => 408, 'message' => 'Request timeout'])
            ->push(['code' => 400, 'message' => 'File tidak bisa diunduh'])]);
        $this->actingAsAdmin();
        $this->startChat();

        $this->send($this->realUpload('a.pdf', $this->pdfBytes()))->assertCreated();
        $message = Message::sole();
        $this->assertSame('queued', $message->delivery_status, 'Percobaan pertama 408: tetap antre.');

        (new SendWhatsappMessage($message->id))->handle(app(BalesOtomatisClient::class));

        $this->assertSame('failed', $message->fresh()->delivery_status);
        $this->assertStringContainsString('File tidak bisa diunduh', $message->fresh()->delivery_error);
    }

    public function test_send_image_client_payload(): void
    {
        BalesOtomatisClient::fromConfig()->sendImage('62811', 'https://x/y.png');

        [$request] = $this->gatewayRequests();
        $this->assertSame(['api_key' => 'kode-akses-uji', 'number_id' => self::NUMBER_ID, 'phone_no' => '62811', 'message' => '', 'image_url' => 'https://x/y.png'], $request['data']);
    }

    // ------------------------------------------------------------ route gateway

    private function outboxMessage(array $attributes = []): Message
    {
        Storage::disk('media')->put('wa-outbox/1/a.pdf', $this->pdfBytes());

        return ($this->chat ?? $this->startChat())->messages()->create(array_merge([
            'sender_type' => 'petugas', 'message_type' => 'document', 'attachment_path' => 'wa-outbox/1/a.pdf',
            'attachment_name' => 'Formulir.pdf', 'sent_at' => now(),
        ], $attributes));
    }

    public function test_signed_url_serves_outbox_file_without_login(): void
    {
        $message = $this->outboxMessage();
        $url = URL::temporarySignedRoute('media.gateway', now()->addMinutes(30), ['message' => $message->id, 'nama' => 'formulir.pdf']);

        $response = $this->get($url)->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($this->pdfBytes(), $response->streamedContent());
    }

    public function test_unsigned_tampered_or_expired_url_is_rejected(): void
    {
        $message = $this->outboxMessage();

        $this->get("/media/wa/{$message->id}/formulir.pdf")->assertForbidden();

        $url = URL::temporarySignedRoute('media.gateway', now()->addMinutes(30), ['message' => $message->id, 'nama' => 'formulir.pdf']);
        $this->get(str_replace('/formulir.pdf?', '/lain.pdf?', $url))->assertForbidden();

        $expired = URL::temporarySignedRoute('media.gateway', now()->addMinutes(30), ['message' => $message->id, 'nama' => 'formulir.pdf']);
        Carbon::setTestNow(now()->addMinutes(31));
        $this->get($expired)->assertForbidden();
    }

    public function test_gateway_route_never_serves_citizen_media(): void
    {
        $this->startChat();
        Storage::disk('media')->put('wa-media/1/ktp.jpg', $this->jpegBytes());
        $citizen = $this->chat->messages()->create(['sender_type' => 'user', 'message_type' => 'image', 'attachment_path' => 'wa-media/1/ktp.jpg', 'sent_at' => now()]);
        $phone = $this->chat->messages()->create(['sender_type' => 'petugas', 'message_type' => 'image', 'attachment_path' => 'wa-media/1/ktp.jpg', 'sent_at' => now()]);

        foreach ([$citizen, $phone] as $message) {
            $url = URL::temporarySignedRoute('media.gateway', now()->addMinutes(30), ['message' => $message->id, 'nama' => 'x.jpg']);
            $this->get($url)->assertNotFound();
        }
    }

    // ------------------------------------------------------------ echo outgoing_chat

    /** Respons prod send_personal_file/message: tanpa message_id (id baru diketahui dari echo). */
    private function fakeProdGateway(): void
    {
        $this->refakeHttp(['*' => Http::response(['code' => '200', 'message' => 'Successfully.', 'type' => 'successfully'])]);
    }

    public function test_echo_of_dashboard_file_without_caption_is_matched_not_duplicated(): void
    {
        $this->fakeProdGateway();
        $this->actingAsAdmin();
        $this->startChat();
        $this->send($this->realUpload('a.pdf', $this->pdfBytes()))->assertCreated();
        $sent = Message::sole();

        $this->postWebhook($this->incomingPayload([
            'message_id' => '3EB0ECHOFILE', 'message_body' => null, 'has_media' => true,
            'media_mime' => 'application/pdf', 'media_body' => base64_encode($this->pdfBytes()),
        ], 'outgoing_chat'))->assertOk();

        $this->assertSame(1, Message::count());
        $this->assertSame('3EB0ECHOFILE', $sent->fresh()->external_message_id);
        $this->assertCount(1, Storage::disk('media')->allFiles(), 'Media echo tidak disimpan ulang.');
    }

    public function test_echo_of_dashboard_photo_with_caption_is_matched(): void
    {
        $this->fakeProdGateway();
        $this->actingAsAdmin();
        $this->startChat();
        $this->send($this->realUpload('a.png', $this->pngBytes()), 'Contoh foto')->assertCreated();
        $this->send($this->realUpload('b.png', $this->pngBytes()), 'Contoh lain')->assertCreated();

        $this->postWebhook($this->incomingPayload([
            'message_id' => '3EB0B', 'message_body' => 'Contoh lain', 'has_media' => true,
            'media_mime' => 'image/png', 'media_body' => base64_encode($this->pngBytes()),
        ], 'outgoing_chat'))->assertOk();

        $this->assertSame(2, Message::count());
        $this->assertSame('3EB0B', Message::where('message_text', 'Contoh lain')->value('external_message_id'));
        $this->assertNull(Message::where('message_text', 'Contoh foto')->value('external_message_id'));
    }
}

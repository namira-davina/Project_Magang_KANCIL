<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BotHelpers;
use Tests\Concerns\MediaFixtures;
use Tests\TestCase;

/**
 * kancil:media-pulihkan: pulihkan berkas dari webhook_events, isi ukuran berkas lama, dry-run default, idempoten.
 */
class RestoreMediaCommandTest extends TestCase
{
    use BotHelpers, MediaFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureIntegration();
        Storage::fake('media');
    }

    /** Pesan petugas dari HP kantor (sebelum fitur ini) tanpa berkas, plus event sumbernya. */
    private function phoneMessageWithEvent(string $id = '3EB0HP'): Message
    {
        WebhookEvent::create(['type' => 'outgoing_chat', 'message_id' => $id, 'payload' => $this->incomingPayload([
            'message_id' => $id, 'message_body' => null, 'has_media' => true, 'media_mime' => 'image/jpeg',
            'media_body' => base64_encode($this->jpegBytes()),
        ], 'outgoing_chat')]);

        return ($this->chat ?? $this->startChat())->messages()->create([
            'sender_type' => 'petugas', 'message_type' => 'image', 'external_message_id' => $id, 'sent_at' => now(),
        ]);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $message = $this->phoneMessageWithEvent();

        $this->artisan('kancil:media-pulihkan')
            ->expectsOutputToContain('Dry-run')
            ->assertSuccessful();

        $this->assertNull($message->fresh()->attachment_path);
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_apply_restores_missing_file_from_webhook_event(): void
    {
        $message = $this->phoneMessageWithEvent();

        $this->artisan('kancil:media-pulihkan', ['--apply' => true])->assertSuccessful();

        $message->refresh();
        $this->assertStringStartsWith('wa-media/', $message->attachment_path);
        $this->assertSame('image/jpeg', $message->attachment_mime);
        $this->assertSame(strlen($this->jpegBytes()), $message->attachment_size);
        $this->assertSame($this->jpegBytes(), Storage::disk('media')->get($message->attachment_path));
    }

    public function test_existing_file_only_fills_size(): void
    {
        Storage::disk('media')->put('wa-media/1/a.pdf', $this->pdfBytes());
        $message = $this->startChat()->messages()->create([
            'sender_type' => 'user', 'message_type' => 'document', 'attachment_path' => 'wa-media/1/a.pdf', 'sent_at' => now(),
        ]);

        $this->artisan('kancil:media-pulihkan', ['--apply' => true, '--isi-ukuran' => true])->assertSuccessful();

        $message->refresh();
        $this->assertSame('wa-media/1/a.pdf', $message->attachment_path);
        $this->assertSame(strlen($this->pdfBytes()), $message->attachment_size);
        $this->assertSame('application/pdf', $message->attachment_mime);
    }

    public function test_message_without_source_is_reported_and_left_alone(): void
    {
        $message = $this->startChat()->messages()->create(['sender_type' => 'user', 'message_type' => 'image', 'external_message_id' => 'HILANG', 'sent_at' => now()]);

        $this->artisan('kancil:media-pulihkan', ['--apply' => true])
            ->expectsTable(['Hasil', 'Jumlah'], [
                ['dipulihkan', 0], ['ukuran diisi', 0], ['sudah lengkap', 0], ['tanpa sumber', 1], ['gagal', 0],
            ])
            ->assertSuccessful();

        $this->assertNull($message->fresh()->attachment_path);
    }

    public function test_is_idempotent(): void
    {
        $message = $this->phoneMessageWithEvent();

        $this->artisan('kancil:media-pulihkan', ['--apply' => true])->assertSuccessful();
        $path = $message->fresh()->attachment_path;
        $this->artisan('kancil:media-pulihkan', ['--apply' => true])->assertSuccessful();

        $this->assertSame($path, $message->fresh()->attachment_path);
        $this->assertCount(1, Storage::disk('media')->allFiles());
    }
}

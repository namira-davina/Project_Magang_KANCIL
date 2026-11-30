<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Metadata lampiran pesan (MIME, ukuran, nama asli) sebagai kolom, bukan hanya di meta.
 * Data lama diisi dari meta.media_mime / meta.media_name; ukuran diisi `kancil:media-pulihkan --isi-ukuran`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('attachment_mime', 100)->nullable()->after('attachment_path');
            $table->unsignedInteger('attachment_size')->nullable()->after('attachment_mime');
            $table->string('attachment_name', 255)->nullable()->after('attachment_size');
        });

        DB::table('messages')
            ->where('message_type', '!=', 'text')
            ->whereNotNull('meta')
            ->select(['id', 'meta'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $meta = json_decode((string) $row->meta, true);

                    if (! is_array($meta)) {
                        continue;
                    }

                    $mime = isset($meta['media_mime']) ? strtolower(trim(explode(';', (string) $meta['media_mime'])[0])) : null;
                    $name = isset($meta['media_name']) ? mb_substr((string) $meta['media_name'], 0, 255) : null;

                    if ($mime || $name) {
                        DB::table('messages')->where('id', $row->id)->update([
                            'attachment_mime' => $mime ? mb_substr($mime, 0, 100) : null,
                            'attachment_name' => $name,
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['attachment_mime', 'attachment_size', 'attachment_name']);
        });
    }
};

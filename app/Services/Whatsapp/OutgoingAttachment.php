<?php

namespace App\Services\Whatsapp;

use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Whitelist lampiran yang boleh dikirim petugas ke WhatsApp. MIME dari isi berkas (finfo), bukan ekstensi;
 * ekstensi hanya dipakai untuk membedakan berkas Office yang terdeteksi sebagai zip/OLE generik.
 */
final class OutgoingAttachment
{
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /** MIME => ekstensi yang konsisten dengannya. */
    public const ALLOWED = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'application/pdf' => ['pdf'],
        'application/msword' => ['doc'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.ms-excel' => ['xls'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
    ];

    /** Gambar dikirim sebagai foto (send_personal_message + image_url); sisanya sebagai berkas. */
    public const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /** MIME final bila berkas diizinkan, null bila ditolak. */
    public static function allowedMime(UploadedFile $file): ?string
    {
        $detected = strtolower((string) $file->getMimeType());
        $extension = strtolower($file->getClientOriginalExtension());

        if (isset(self::ALLOWED[$detected])) {
            return in_array($extension, self::ALLOWED[$detected], true) ? $detected : null;
        }

        // libmagic lama kadang mengenali docx/xlsx sebagai zip, doc/xls sebagai OLE generik.
        if (in_array($detected, ['application/zip', 'application/octet-stream'], true) && in_array($extension, ['docx', 'xlsx'], true)) {
            return self::isOfficeOpenXml($file->getRealPath())
                ? ($extension === 'docx' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                : null;
        }

        if (in_array($detected, ['application/cdfv2', 'application/x-ole-storage'], true) && in_array($extension, ['doc', 'xls'], true)) {
            return $extension === 'doc' ? 'application/msword' : 'application/vnd.ms-excel';
        }

        return null;
    }

    private static function isOfficeOpenXml(string $path): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return false;
        }

        $ok = $zip->locateName('[Content_Types].xml') !== false;
        $zip->close();

        return $ok;
    }
}

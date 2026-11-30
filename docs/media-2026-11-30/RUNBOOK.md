# Runbook: Lampiran di Menu Percakapan (rilis 30 Nov 2026)

Semua langkah di server dijalankan oleh pemilik server (butuh `sudo`). Path app: `/var/www/dashboard.kancilsapa.com`.

## 1. Sebelum merge

```bash
cd /var/www/dashboard.kancilsapa.com

# Cek berkas media yang sudah ada (dilihat sebagai www-data; user admin tidak bisa membaca folder 0700)
sudo -u www-data find storage/app/private/wa-media -type f | wc -l

# Backup DB + folder media
mysqldump --single-transaction kancilsapa | gzip > ~/backup/kancilsapa_db_$(date +%Y%m%d_%H%M)_pre-media.sql.gz
sudo tar czf ~/backup/wa-media_$(date +%Y%m%d).tgz -C storage/app/private wa-media && chmod 600 ~/backup/wa-media_*.tgz
```

## 2. Batas unggah PHP/nginx (wajib agar media > ~5 MB tidak hilang)

Saat ini `post_max_size=8M`, `upload_max_filesize=2M`, nginx `client_max_body_size 10m`. Webhook media 10 MB ≈ 13,4 MB JSON base64.

```bash
printf "upload_max_filesize = 12M\npost_max_size = 20M\n" | sudo tee /etc/php/8.4/fpm/conf.d/99-kancil-upload.ini
# di /etc/nginx/conf.d/dashboard.kancilsapa.com.conf: client_max_body_size 20m;
sudo nginx -t && sudo systemctl reload nginx && sudo systemctl reload php8.4-fpm
```

## 3. Merge PR → CI deploy otomatis (git pull, migrate, optimize:clear, queue:restart)

Migrasi menambah kolom nullable `messages.attachment_mime/size/name` dan mengisinya dari `meta` untuk data lama.

## 4. Lengkapi dan pulihkan media lama (sebelum ±24 Des 2026, retensi webhook_events 30 hari)

```bash
sudo -u www-data php artisan kancil:media-pulihkan --isi-ukuran            # dry-run, baca tabelnya
sudo -u www-data php artisan kancil:media-pulihkan --isi-ukuran --apply
```

Harapan: lampiran pemohon = "ukuran diisi"; foto/berkas yang dikirim dari HP kantor (±38) = "dipulihkan".

## 5. Cek pasca-deploy

- Buka 3 percakapan berlampiran: foto (thumbnail + perbesar), PDF (Buka/Unduh), DOCX (Unduh).
- Kirim foto + PDF dari dashboard ke nomor uji (bukan pemohon): foto tampil sebagai foto, PDF bernama sesuai berkas, tidak ada pesan ganda di dashboard.
- `tail -n 100 storage/logs/laravel.log`: tidak ada "Gagal menyimpan media WhatsApp".

## Rollback

- `git revert` merge commit di `main` (CI deploy ulang). Kolom baru aditif dan nullable: tidak perlu `migrate:rollback`.
- Berkas tetap di `storage/app/private/wa-media` dan `wa-outbox`; kode lama tetap membaca `wa-media`.
- Batas PHP/nginx boleh dibiarkan.

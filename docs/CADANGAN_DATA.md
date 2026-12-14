# Cadangan data

Perintah `php artisan backup:data` menyimpan:
- `database.sql.gz` — seluruh database `sentimena_dashboard` (trade, tanda di chart, berita, harga, pengguna);
- `storage-app.tar.gz` — `storage/app` (catatan uji maju, rencana trade, tebakan harian, model prediksi).

Lokasi: `~/Backups/KeySignal/<tanggal_jam>/` (ubah dengan `BACKUP_DIR` di `.env`). Disimpan 14 cadangan terbaru.
Jadwal: dicek tiap jam (`routes/console.php`), jalan sekali sehari.

## Tidak ikut dicadangkan
- `.env` (kata sandi dan kunci aplikasi): simpan salinannya sendiri di tempat aman.
- `storage/app/sentiment_model` (~18 GB model sentimen) dan `backup_data_latih_*`.
- Kode (sudah di git). Database proyek lain di XAMPP.

## Penting
Folder cadangan ada di disk yang sama dengan datanya. Kalau laptop rusak atau hilang, cadangan ikut hilang.
Salin ke disk luar atau penyimpanan awan. Isinya memuat email dan hash kata sandi, jadi jangan dibagikan.

## Memulihkan
Pulihkan ke database BARU dulu (tidak menimpa yang lama), cek isinya, baru pindahkan `DB_DATABASE` di `.env`:

```bash
/Applications/XAMPP/xamppfiles/bin/mysql -uroot -h127.0.0.1 -e "create database sentimena_pulih"
```

```bash
gunzip -c ~/Backups/KeySignal/<tanggal_jam>/database.sql.gz | /Applications/XAMPP/xamppfiles/bin/mysql -uroot -h127.0.0.1 sentimena_pulih
```

Untuk berkas, ekstrak ke folder sementara lalu salin yang dibutuhkan:

```bash
mkdir -p /tmp/pulih && tar -xzf ~/Backups/KeySignal/<tanggal_jam>/storage-app.tar.gz -C /tmp/pulih
```

Uji pemulihan terakhir: 14 Des 2026 — 31 tabel, jumlah baris tabel utama sama persis.

> 14 Des 2026: user memilih cadangan **tetap lokal** (tidak ke iCloud/awan). Jangan diarahkan ke penyimpanan awan tanpa diminta.

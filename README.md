# KeySignal

Platform riset saham Bursa Efek Indonesia: mengumpulkan data harga dan berita, menyaring serta
memeringkat saham, lalu **menguji dan mencatat secara terbuka apakah sebuah temuan benar-benar bisa
dipakai**. Dibangun dengan Laravel, dengan komponen model di Python.

> **Bukan saran investasi.** Per Desember 2026 belum ada satu pun strategi di proyek ini yang terbukti
> menguntungkan setelah biaya dan aman dipakai dengan uang asli. Tidak ada order otomatis ke broker.

![Halaman Skor Saham](docs/screenshots/skor-saham.png)

**Daftar isi:** [Mulai cepat](#mulai-cepat) · [Tampilan](#tampilan) · [Fitur](#fitur) ·
[Status bukti](#status-bukti) · [Arsitektur](#arsitektur) · [Data dan jadwal](#data-dan-jadwal) ·
[Menjalankan](#menjalankan-secara-lokal) · [Operasional](#operasional) · [Pengembangan](#pengembangan)

## Mulai cepat

Butuh PHP 8.3+, Composer, MySQL/MariaDB, dan Node 18+. Buat database kosong bernama
`sentimena_dashboard`, lalu:

```bash
git clone https://github.com/LuthfiMirza/Implementasi-Analisis-Sentimen-BeritaSaham.git keysignal
cd keysignal
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm install && npm run build
php artisan serve
```

Buka `http://127.0.0.1:8000` dan masuk dengan `user@sentimena.test`, kata sandi `password`. Aplikasi
sudah bisa dijelajahi dengan **data contoh**; untuk data pasar asli lihat
[Menjalankan secara lokal](#menjalankan-secara-lokal).

## Tampilan

Diambil dari data 10 Desember 2026.

**Rapor Akurasi.** Setiap pilihan dicatat sebelum bursa buka, lalu hasilnya dihitung otomatis, termasuk
yang rugi. (Baris catatan trade pribadi disembunyikan dari gambar.)

![Rapor Akurasi](docs/screenshots/rapor.png)

**Screener.** Saring 900+ saham berdasarkan rasio keuangan dan likuiditas.

![Screener](docs/screenshots/screener.png)

**Radar ARA.** Daftar saham di batas atas, berikut apa yang dulu terjadi bila dikejar besok paginya.

![Radar ARA](docs/screenshots/radar-ara.png)

**Jejak Dana Besar** dan **Efek Berita.** Keduanya menampilkan hasil uji di halaman yang sama.

![Jejak Dana Besar](docs/screenshots/jejak-dana.png)

![Efek Berita](docs/screenshots/berita-efek.png)

## Prinsip kerja

1. **Aturan dikunci sebelum diuji.** Protokol di-commit dulu, baru hasilnya dilihat.
2. **Biaya dihitung.** Setiap hasil trading dipotong 0,8% sekali beli dan jual.
3. **Ada pembanding.** Dibandingkan dengan beli acak, pasar, atau tingkat dasar.
4. **Uji maju sebelum percaya.** Pilihan dicatat sebelum bursa buka dan tidak bisa diubah belakangan.
5. **Hasil negatif disimpan,** tidak dihapus atau diganti dengan percobaan sampai tampak bagus.
6. **Jenis data ditulis di layar.** Tidak ada data real-time.

## Fitur

### Pasar

| Halaman | Isi | Data |
|---|---|---|
| Dashboard | harga, status pasar dari IHSG, suasana berita per saham | Yahoo (tertunda), berita |
| Berita | berita saham multi-sumber dengan label sentimen | berita |
| Efek Berita | apakah harga bergerak berbeda setelah berita positif atau negatif | IDX, berita |
| Market Alerts | volume tak wajar, gap harga, arus asing | IDX akhir hari |
| Market Intelligence | laporan riset kondisi pasar | Yahoo, berita |

### Saham

| Halaman | Isi | Data |
|---|---|---|
| Screener | saring 900+ saham: PER, PBV, ROE, DER, likuiditas | IDX, fundamental mingguan |
| Skor Saham | peringkat 0–100 dari rumus tetap; Smart Pick saat tren IHSG naik | IDX, fundamental, berita |
| Radar ARA | saham di atau dekat batas atas harian dan lonjakan volume | IDX |
| Jejak Dana Besar | arus asing dan ukuran transaksi (perkiraan, bukan data broker) | IDX |
| Rapor Akurasi | hasil semua pilihan yang tercatat sebelum bursa buka | IDX |
| Watchlist | saham pantauan pribadi | Yahoo, berita |
| Prediksi | arah harga dari model beserta riwayat ujinya | Yahoo, berita |

### Trading dan riset

| Halaman | Isi |
|---|---|
| Rencana Trade | hitung jumlah lot dari rugi yang sanggup ditanggung |
| Trade Journal, Live Monitor | catatan posisi dan jarak ke trailing stop |
| Signal Radar, Radar Log, BSJP Tracker | pencatatan sinyal eksperimen (belum terbukti) |
| Lab Pola | grafik, penanda manual, label pola otomatis |
| Backtest DSS, Evaluasi Model, Audit Sentimen | pemeriksaan model dan label |
| Glosarium | arti istilah dalam bahasa sehari-hari |

## Status bukti

Ringkasan per 8 Desember 2026. Rinciannya ada di laporan yang ditautkan.

| Yang diuji | Hasil | Laporan |
|---|---|---|
| Strategi harian per trade (aturan sendiri dan setup umum) | tidak ada yang lolos | [TM1](reports/research_tm1_time_machine_20261203.md) |
| 360 kombinasi long/short pada bar 1 jam | tidak ada yang positif setelah biaya | [HG1](quant/research_hg1/LAPORAN.md) |
| Model prediksi arah | akurasi arah sekitar 40% (tebakan acak 33%), belum menjadi untung | [PRED1](docs/research/PRED1_PLAN_perbaikan_prediksi.md) |
| Peringkat relatif antar saham | tidak lulus gerbang | [PRED1 T8](reports/pred1_T8.md) |
| Mengikuti net beli asing | rugi, tidak dipakai | [FNB1](docs/research/FOREIGN_NET_BUY_PROTOCOL.md) |
| Efek berita ke harga | tidak ada efek yang terbukti | [SC3](reports/sc3_20261208.md) |
| Saham yang baru ARA | besoknya lebih sering ARA lagi (13% vs 0,6%), tetapi dibeli di harga buka rata-rata −4,3% | [SC4](reports/sc4_20261208.md) |
| Jejak dana besar | tidak ada yang menghasilkan untung | [SC5](reports/sc5_20261208.md) |
| Filter tren IHSG (SMA50 > SMA200) | berguna sebagai rem: penurunan terdalam sekitar separuh | [R5](reports/research_r5_trend_following_20261201.md) |
| Keranjang 10 saham momentum | mengalahkan IHSG dan pilihan acak, **tetapi pernah turun 54%**; sedang diuji maju | [R6](reports/research_r6_keranjang_momentum_20261201.md) |
| Skor Saham | belum bisa diuji ke belakang; uji maju sejak Desember 2026 | [SC6](reports/sc6_20261208.md) |

Jadwal penilaian: Skor Saham paling cepat Juni 2027, keranjang momentum November 2027.

## Arsitektur

```
Sumber berita ──► agregasi & dedup ──► sentimen (aturan + IndoBERT) ─┐
IDX (akhir hari) ────────────────────────────────────────────────────┤
Yahoo Finance (harian, intraday tertunda, fundamental) ──────────────┤
                                                                     ▼
                                              MySQL ──► layanan analitik Laravel
                                                │                    │
                              FastAPI (prediksi, sentimen)           ▼
                                                          halaman web ──► Rapor Akurasi
                                                                          (catatan append-only)
```

| Lapisan | Teknologi |
|---|---|
| Backend | PHP 8.3, Laravel 13, MySQL |
| Antarmuka | Blade, Alpine.js, Tailwind CSS, Vite, Chart.js |
| Model | Python 3, FastAPI, scikit-learn, pandas, IndoBERT (transformers) |
| Pengujian | PHPUnit, Laravel Pint |

## Data dan jadwal

| Jenis | Sumber | Keterangan |
|---|---|---|
| Akhir hari | ringkasan saham IDX | OHLC, volume, nilai, frekuensi, arus asing |
| Harian | Yahoo Finance | riwayat harga yang sudah disesuaikan pemecahan saham |
| Intraday | Yahoo Finance | tertunda sekitar 10–15 menit |
| Fundamental | Yahoo Finance | mingguan; angka yang tidak konsisten disembunyikan |
| Berita | RSS, GNews, NewsAPI, GDELT, Finnhub, OJK | label sentimen dari model, bisa salah |

Semua jadwal ada di [`routes/console.php`](routes/console.php). Yang paling penting (WIB):

| Waktu | Tugas |
|---|---|
| tiap 5 menit pada jam bursa | harga intraday |
| 15:10 | harga harian Yahoo |
| 18:30 | uji maju keranjang momentum |
| 18:35 | ringkasan harian IDX |
| 19:00 dan 19:15 | catat pilihan ke rapor, lalu hitung hasilnya |
| 08:30 dan 08:45 | susulan data IDX dan rapor sebelum bursa buka |
| Senin 07:00 | fundamental |
| Sabtu pagi | hitung ulang statistik Efek Berita, Radar ARA, Jejak Dana |

## Menjalankan secara lokal

Setelah langkah [Mulai cepat](#mulai-cepat). Skrip Python membutuhkan Python 3.9+.

**Akun contoh** dari seeder: `admin@sentimena.test` dan `user@sentimena.test`, kata sandi `password`.
Ganti sebelum aplikasi bisa diakses orang lain.

> **Data seeder adalah data contoh,** bukan harga pasar. Baris `stock_prices` dengan `source='seed'`
> harus dikeluarkan dari analisis apa pun.

**Data pasar asli** (perintah di bawah hanya simulasi sampai diberi `--write`):

```bash
php artisan stocks:sc0-sync-master
php artisan prices:sc0-backfill --years=2
php artisan stocks:sc1-fundamentals
```

**Konfigurasi `.env` yang perlu diperiksa:**

| Variabel | Fungsi |
|---|---|
| `NEWS_PROVIDER` | bawaan `mock`; isi `multi` untuk berita asli |
| `LIVE_MARKET_PROVIDER`, `MARKET_DATA_BASE_URL` | sumber harga intraday |
| `SENTIMENT_ENGINE`, `PYTHON_SENTIMENT_ENDPOINT` | `rule_based`, `python`, atau `hybrid` |
| `PREDICTION_ENGINE`, `PYTHON_PREDICTION_ENDPOINT` | `baseline` atau `python` |
| `PYTHON_BINARY` | interpreter untuk skrip Python |

**Lingkungan Python untuk data harga** (dipakai pembaruan riwayat harga dan beberapa test):

```bash
python3 -m venv quant/.venv-fundamentals
quant/.venv-fundamentals/bin/pip install yfinance pandas
```

**Layanan model (opsional).** Berkas model tidak ikut repo dan perlu dilatih sendiri
(`php artisan prediction:retrain-production`). Paket Python: `fastapi`, `uvicorn`, `pandas`, `scikit-learn`, `joblib`,
`yfinance`, `torch`, `transformers`.

```bash
./start_prediction_api.sh
./start_sentiment_api.sh
```

**Penjadwal.** Pakai satu saja, jangan dua sekaligus: `php artisan schedule:work` saat pengembangan,
atau satu baris cron `* * * * * php artisan schedule:run`.

## Operasional

**Mengisi data IDX yang bolong.** IDX kadang memblokir pengambilan otomatis. Kalau tanggal "Data bursa"
di Market Alerts tertinggal:

1. Buka di browser, ganti tanggalnya:
   `https://www.idx.co.id/primary/TradingSummary/GetStockSummary?length=9999&start=0&date=YYYYMMDD`
2. Simpan sebagai `YYYYMMDD.json` di `storage/app/idx_inbox/`.
3. Muat:

```bash
php artisan idx:fetch-daily-summary --recover
```

Supaya pilihan hari itu dihitung di rapor, data harus masuk sebelum pencatatan pukul 08:45 hari bursa
berikutnya. Data yang terlambat tetap dimuat, tetapi pilihannya tidak diisi surut.

**Perintah lain yang sering dipakai:**

| Perintah | Fungsi |
|---|---|
| `php artisan news:fetch --limit=20` | ambil berita |
| `php artisan stocks:fetch-history --days=90` | harga harian |
| `php artisan rapor:collect` | pratinjau pilihan yang akan dicatat (`--write` untuk mencatat) |
| `php artisan scheduler:catch-up` | jalankan ulang tugas yang terlewat |

Rincian pengaturan berita, OJK, evaluasi, dan paper trading: [docs/operasional.md](docs/operasional.md).

## Pengembangan

```bash
php artisan test
vendor/bin/pint
```

Pada clone baru (setelah lingkungan Python di atas dibuat), sekitar 15 dari 829 test masih gagal karena
membutuhkan data harga, berkas model, atau pengaturan lokal yang tidak ikut repo.

Aturan repo:

- Jangan `git add -A`; repo ini bercampur data dan log hasil generate.
- Setelah mengubah Blade, jalankan `npm run build` (`public/build` tidak ikut git).
- Fitur baru yang menyiratkan "beli" harus punya protokol di `docs/research/` yang di-commit sebelum
  hasilnya dilihat, dan dicatat ke Rapor Akurasi.
- Model produksi dilatih ulang lewat gerbang pengaman; jangan ditimpa manual.
- Jangan menembus proteksi bot situs sumber data.

```
app/Console/Commands/   perintah artisan dan tugas terjadwal
app/Services/           logika per domain (News, Sentiment, Prediction, Radar, Rapor, Stocks, Trading)
quant/                  skrip Python: model, layanan API, riset
docs/research/          protokol uji yang dikunci
reports/                hasil riset, termasuk yang gagal
plan.md                 catatan berjalan temuan dan perbaikan
tests/                  PHPUnit
```

Berkas data besar (CSV hasil riset, tabel indikator) tidak disertakan di repo; dibuat ulang lewat skrip
di `quant/`.

## Latar belakang

Berawal sebagai skripsi Sistem Informasi tentang analisis sentimen berita saham (nama lama:
Sentimena), dibuat oleh Luthfi dan Keysha. Skripsinya sudah selesai; proyek dilanjutkan sebagai
KeySignal untuk riset trading. Dokumen masa skripsi ada di [docs/skripsi.md](docs/skripsi.md).

Lisensi: [MIT](LICENSE).

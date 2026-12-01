# R5 — Ikuti Tren (Pasar & Saham), Keluar Saat Tren Rusak, dan Aliran Dana — Plan Eksekusi

> **Status**: PLAN — siap dieksekusi oleh sesi Claude terpisah. Ditulis 1 Des 2026.
> **Sifat**: riset **read-only**. Tidak ada perubahan kode live, database, scheduler, atau trade.
> **Wajib baca dulu**: `CLAUDE.md`; `reports/research_tp3_tanpa_sl_20261201.md` (kenapa arah riset
> pindah ke tren); `reports/research_r1b_gabungan_oos_2021_2025.md` &
> `reports/research_r4_momentum_oos_2021_2025.md` (metodologi & kegagalan sebelumnya);
> memori proyek soal BUMI/DEWA (TP/SL sempit memotong untung, sumber untung = tren + memegang).
>
> **Pertanyaan user (1 Des 2026):**
> 1. Bagaimana mengenali kapan pasar sedang tren naik, supaya kita ikut tren?
> 2. Bagaimana ikut "bandar" keluar-masuk? Data apa yang dibutuhkan, sudah ada atau belum?
> 3. Bagaimana memegang selama tren tanpa target kecil, dan keluar hanya kalau trennya rusak?
>
> **Keputusan bisnis yang berlaku**: Challenge modal riil Rp18 jt **DITUNDA**. Hasil R5 hanya
> menentukan apakah ada kandidat untuk **paper forward test**, bukan langsung uang riil.

---

## 0. Ringkasan untuk eksekutor

| Bagian | Pertanyaan | Data | Bisa di-backtest? |
|---|---|---|---|
| **A** | Kapan **pasar (IHSG)** sedang tren naik? | IHSG harian 2001–2026 | **Ya, 25 tahun** |
| **B** | Saham mana yang dibeli saat tren, dan **kapan keluar** (tren rusak, tanpa target) | Harga harian 58 saham 2000–2026 + 130 saham 2021–2026 | **Ya** |
| **C** | Aliran dana asing / "bandar" | Asing: 6 bulan saja; broker summary: **tidak ada** | **Tidak** (deskriptif + mulai kumpul data) |

Urutan: **A → B → C**. B memakai filter pasar dari A. C berdiri sendiri.

Aturan umum (sama seperti R1-B/R4):
- Repo: `/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app`.
- MySQL: `nc -z 127.0.0.1 3306`; kalau mati →
  `launchctl kickstart -k gui/$(id -u)/com.luthfimirza.mariadb.autostart`.
- Folder kerja baru: `quant/research_r5/`, output ke `output/research_r5/`, laporan ke `reports/`.
- `git status -sb` di awal; jangan sentuh file yang sudah dirty. Stage eksplisit; jangan commit cache.
- Jangan kirim Telegram; jangan jalankan command terjadwal.
- **Sebelum menjalankan uji apa pun, commit amandemen terkunci** (§1) di akhir file plan ini.

---

## 1. Amandemen terkunci (commit DULU)

Tambahkan di akhir file ini bagian `## Amandemen terkunci R5 (tanggal)` yang menyalin ringkas:
definisi tren pasar (§A.2), aturan masuk & keluar saham (§B.2–B.3), periode (§A.3, §B.4),
ambang lulus (§A.5, §B.6), dan perubahan apa pun setelah membaca data, beserta alasannya.
Commit: `docs(r5): lock trend-following amendment before running`. Hash ini harus lebih awal dari
commit hasil.

---

## 2. Inventaris data (sudah dicek 1 Des 2026)

| Data | Lokasi | Rentang | Status untuk R5 |
|---|---|---|---|
| IHSG harian | `data/stocks/IHSG.csv` (kolom `Date,Adj Close,Close,High,Low,Open,Volume`) | **2001-01-02 → 2026-07-31** | Utama untuk Bagian A. Sambung ke 2026-11-30 via `yfinance` `^JKSE`; cek tumpang-tindih Jun–Jul 2026 cocok (selisih close ≤0,5%) |
| Harga harian 58 saham (histori panjang) | `data/stocks/{TICKER}.csv` (kolom `date,open,high,low,close,adj_close,volume,...`) | mulai 2000–2004 (GOTO 2022) → ~Agu 2026 | Utama untuk Bagian B periode panjang. ⚠️ Daftar saham ini = saham besar yang **masih ada sekarang** (bias survivorship, lihat §B.7) |
| Harga harian 130 saham | MySQL `stock_prices` source `yahoo_history_incremental` + `quant/research_r1/price_adjustments.json` (loader `quant/research_r1/load_data.py::load_prices`) | 2021-09-02 → 2026-11-30 | Bagian B periode akhir & universe lebih luas |
| Bar 15 menit | MySQL `intraday_prices` (`` `interval`='15m' ``) | 2026-08-26 → sekarang, 131 saham | Hanya untuk cek eksekusi, bukan backtest |
| Aliran dana asing harian per saham | MySQL `idx_daily_summaries` (`foreign_buy, foreign_sell, foreign_net, foreign_net_value, value, volume`), source `idx_scrape` | **2026-05-29 → 2026-11-27** (94 hari bursa, 965 saham) | **Terlalu pendek untuk backtest.** Deskriptif + forward saja (Bagian C) |
| Kepemilikan KSEI (asing/lokal) | MySQL `ksei_ownerships` | **1 snapshot** (Sep 2026, 24 baris) | Belum bisa dipakai. Jadwal `ksei:fetch-ownership` bulanan ada di `routes/console.php`, tapi isinya belum bertambah → cek kenapa (Bagian C) |
| **Broker summary / "bandarmologi"** (siapa broker yang beli & jual per saham per hari) | **Tidak ada** di proyek | — | **Tidak tersedia.** Lihat §C.3 |
| Sentimen berita | `news_articles` + analisis sentimen | 2025–2026, coverage per saham rendah (BUMI ~2%) | Tidak dipakai di R5 |

---

## Bagian A — Mengenali tren pasar (IHSG)

### A.1 Tujuan
Menguji apakah aturan tren sederhana di IHSG bisa memisahkan "waktu aman untuk memegang saham"
dari "waktu lebih baik pegang kas", dibandingkan dengan selalu memegang (beli-diamkan).

### A.2 Definisi tren yang diuji (DIKUNCI — tidak boleh ditambah setelah melihat hasil)
Semua dihitung di **close hari t**, dipakai untuk posisi mulai **close hari t+1** (tanpa lookahead):
1. **MA200**: tren naik bila `close > SMA200`.
2. **MA50>MA200**: tren naik bila `SMA50 > SMA200`.
3. **Momentum 6 bulan**: tren naik bila `close / close[t−126] − 1 > 0`.
4. **Donchian**: tren naik dimulai saat `close` = tertinggi 100 hari; berakhir saat `close` = terendah 50 hari.
5. **Gabungan 2-dari-3** (1, 2, 3): tren naik bila minimal 2 dari 3 definisi di atas bilang naik.

Strategi tiap definisi: **pegang IHSG saat tren naik, kas saat tidak** (kas = 0%; laporkan juga
versi kas = 4%/tahun). Biaya 0,4% sekali jalan setiap kali berpindah (masuk ATAU keluar).

### A.3 Periode (DIKUNCI)
- **A-DISC (penemuan)**: 2001-01-02 → 2012-12-31
- **A-VAL1 (cek 1)**: 2013-01-01 → 2020-12-31
- **A-VAL2 (cek 2)**: 2021-01-01 → 2026-11-30

Definisi yang "terbaik" dipilih **hanya** dari A-DISC, berdasarkan **Calmar** (CAGR / |max drawdown|).
Semua lima definisi tetap dilaporkan di semua periode.

### A.4 Metrik
CAGR, max drawdown, Calmar, Sharpe harian (rf = 0), % waktu di pasar, jumlah perpindahan per tahun,
rata-rata lama satu tren, return saat di pasar vs saat di kas (apakah periode kas memang buruk),
serta kurva ekuitas vs beli-diamkan IHSG (PNG).

### A.5 Ambang lulus (DIKUNCI)
Definisi terpilih dari A-DISC **lulus** bila di **A-VAL1 DAN A-VAL2**:
- max drawdown ≤ **70%** dari max drawdown beli-diamkan, **dan**
- Calmar ≥ Calmar beli-diamkan, **dan**
- CAGR ≥ **70%** dari CAGR beli-diamkan.

Kalau lulus → dipakai sebagai **filter pasar** di Bagian B. Kalau gagal → Bagian B tetap jalan
dengan filter "MA200" sebagai default (ditulis di amandemen), dan laporan menyebut filter pasar
tidak terbukti.

---

## Bagian B — Ikut tren saham, keluar saat tren rusak (tanpa target kecil)

### B.1 Tujuan
Menguji gaya "beli saham yang sedang tren naik, pegang selama trennya utuh, keluar hanya bila
tren rusak", pada akun Rp18 jt dengan biaya riil. Ini kebalikan dari target 3% yang terbukti gagal.

### B.2 Aturan masuk (DIKUNCI, 3 varian)
Hanya boleh masuk bila **filter pasar Bagian A = tren naik** pada hari sinyal.
- **E1 Breakout**: `close` hari t = tertinggi 55 hari (Donchian 55).
- **E2 Tren tersusun**: `close > SMA50 > SMA200` dan `SMA50` naik dibanding 20 hari lalu, dan
  hari t adalah hari **pertama** kondisi ini terpenuhi setelah minimal 5 hari tidak terpenuhi.
- **E3 Kekuatan relatif**: setiap akhir bulan, pilih saham dengan return 126 hari (6 bulan) tertinggi
  yang juga `close > SMA200`; masuk di close hari bursa pertama bulan berikutnya.

Entry = **close hari t+1** (E1/E2) atau close hari bursa pertama bulan berikutnya (E3).

### B.3 Aturan keluar (DIKUNCI, 3 varian, TANPA target profit)
- **X1 MA50**: keluar di close bila `close < SMA50`.
- **X2 Trailing ATR**: stop = `puncak close sejak entry − 3 × ATR20`; keluar di close bila
  `close < stop`. Stop hanya boleh naik.
- **X3 Donchian 20**: keluar di close bila `close` = terendah 20 hari.

Plus untuk semua varian:
- **Stop bencana**: keluar di close bila rugi ≥ 15% dari entry (pelindung "nyangkut", bukan stop sempit).
- **Filter pasar padam** (Bagian A bilang tidak tren): keluar di close hari berikutnya. Laporkan juga
  versi tanpa aturan ini.

Total 3 masuk × 3 keluar = **9 kombinasi**. Tidak ada yang lain.

### B.4 Universe & periode (DIKUNCI)
- **U-LONG**: 58 saham di `data/stocks/*.csv` (kecuali IHSG), filter likuiditas point-in-time: rata-rata
  nilai transaksi 20 hari sebelumnya ≥ Rp10 miliar (nominal, tidak disesuaikan inflasi; laporkan
  sensitivitas Rp5 & Rp20 miliar).
  - **B-DISC**: 2004-01-01 → 2012-12-31 (pilih kombinasi terbaik di sini, kriteria: Calmar akun)
  - **B-VAL1**: 2013-01-01 → 2020-12-31
- **U-WIDE**: 130 saham `stock_prices` (+ `price_adjustments.json`), filter ≥ Rp30 miliar point-in-time.
  - **B-VAL2**: 2021-09-02 → 2026-11-30 (warm-up SMA200 → sinyal efektif ~Jun 2022)
- Harga: Close mentah, konsisten dengan riset sebelumnya. Untuk `data/stocks/*.csv`, cek dulu apakah
  `close` vs `adj_close` sudah disesuaikan split (lompatan |ret| ≥ 35% tanpa gerak pasar = curiga);
  pakai seri yang konsisten dan catat pilihannya.

### B.5 Akun & biaya
- Modal Rp18.000.000, maks **4 posisi**, ukuran = 25% ekuitas saat masuk (compounding; laporkan
  juga versi Rp4,5 jt tetap), lot 100 lembar, cek kas, maks 1 posisi per saham.
- Prioritas bila sinyal > slot: return 126 hari tertinggi, lalu kode alfabetis.
- Biaya 0,8% round-trip (sensitivitas 0,4% & 1,2%).

### B.6 Ambang lulus (DIKUNCI)
Kombinasi terpilih dari B-DISC lulus bila di **B-VAL1 DAN B-VAL2** (masing-masing):
- **H1** profit factor ≥ 1,5 dan return akun > 0;
- **H2** return akun > IHSG beli-diamkan **dan** > beli-diamkan rata-rata sama-bobot universe yang sama;
- **H3** rata-rata per trade > **masuk acak** dengan aturan keluar & filter pasar yang sama
  (200× per trade, seed 20261201), selisih ≥ +0,5 pp dan CI95 bawah > 0;
- **H4** tetap positif setelah membuang **5 trade terbaik** (tren menang besar wajar, tapi tidak boleh
  satu-satunya sumber untung);
- **H5** max drawdown akun ≤ 35%.

Vonis: **KANDIDAT FORWARD** (H1–H5 lulus di kedua periode cek) / **LEMAH** (H1 & H5 lulus, sisanya
sebagian) / **TIDAK LAYAK**.

### B.7 Keterbatasan wajib ditulis
- **Survivorship**: 58 saham U-LONG adalah saham besar yang masih ada di 2026. Saham yang dulu
  ditendang dari bursa atau terpuruk tidak ada di data, jadi hasil U-LONG **cenderung terlalu bagus**.
  Karena itu B-VAL2 (U-WIDE, 130 saham termasuk saham kecil/baru) wajib ikut lulus.
- Bar harian: eksekusi di close; gap dan antrean ARA/ARB tidak dimodelkan.
- 9 kombinasi tetap punya risiko kebetulan; pemilihan hanya di B-DISC.

---

## Bagian C — Aliran dana asing & "bandar"

### C.1 Aliran dana asing (data ada, tapi pendek)
`idx_daily_summaries` (source `idx_scrape`) punya beli/jual asing per saham per hari, tapi baru
**94 hari bursa** (29 Mei – 27 Nov 2026). Itu **tidak cukup** untuk backtest yang jujur.

Yang dikerjakan (deskriptif, berlabel EKSPLORATIF):
1. Untuk saham dengan nilai transaksi ≥ Rp30 miliar: hitung `foreign_net_value` harian, jumlah 5 hari,
   dan "streak" hari beli bersih beruntun (`IdxForeignFlowService` sudah punya logika streak, pakai
   ulang bila bisa, read-only).
2. Kelompokkan hari menjadi kuintil aliran asing 5 hari, lalu hitung return saham **5 dan 20 hari
   ke depan** per kuintil (net 0,8%). Bandingkan juga dengan return 5 hari **sebelumnya** (apakah
   asing cuma mengikuti harga yang sudah naik?).
3. Tidak boleh menjadikan hasilnya aturan. Tulis **satu hipotesis forward** yang dikunci di laporan
   (contoh: "saham tren naik [Bagian B] + asing beli bersih 5 hari > 0 lebih baik dari tanpa syarat
   itu"), untuk diuji di data **mulai Des 2026**.

### C.2 Kelangsungan data
- Cek `storage/logs/scheduler.log` & tabel: apakah `idx:fetch-daily-summary` jalan setiap hari bursa
  sejak Mei 2026 (laporkan tanggal yang bolong). **Jangan** menjalankan command-nya; cukup laporkan.
- Cek kenapa `ksei_ownerships` cuma 1 snapshot padahal jadwal bulanan ada. Laporkan penyebab
  (misalnya butuh `--file` manual), jangan perbaiki di R5.

### C.3 Broker summary / "bandarmologi"
Data "broker X akumulasi saham Y" **tidak ada** di proyek dan tidak tersedia gratis dari sumber
resmi per saham per hari. Pilihan (tulis di laporan, **jangan dieksekusi**):
1. Ekspor manual dari platform sekuritas/aplikasi yang user langgan, kalau syarat layanannya
   mengizinkan pemakaian pribadi seperti ini. User yang memutuskan dan mengunduh sendiri.
2. Penyedia data berbayar (vendor data pasar).
3. **Jangan** scraping platform yang melarangnya di syarat layanan.

Tanpa data ini, "ikut bandar" tidak bisa diuji. Pendekatan terdekat yang bisa diuji adalah
**aliran asing** (C.1) dan **volume/nilai transaksi tidak biasa** (sudah ada di harga harian).
Hasil riset lama (FD/FH-1: volume ledakan & volume sesi akhir) dihitung dari data yang sudah
berkali-kali dipakai, jadi hanya boleh jadi hipotesis forward.

---

## 3. Output & laporan

- Kode: `quant/research_r5/{trend_market.py, trend_stocks.py, foreign_flow_descriptive.py, test_r5.py}`.
- Output: `output/research_r5/` (summary JSON, tabel CSV, PNG ekuitas).
- Laporan: `reports/research_r5_trend_following_20261201.md`, urutan:
  1. **Jawaban awam** untuk 3 pertanyaan user (5–8 kalimat).
  2. Bagian A: tabel 5 definisi × 3 periode, definisi terpilih, lulus/gagal.
  3. Bagian B: tabel 9 kombinasi di B-DISC, kombinasi terpilih di B-VAL1 & B-VAL2, H1–H5, vonis,
     ringkasan "Rp18 jt jadi berapa" per periode vs IHSG.
  4. Bagian C: tabel kuintil aliran asing (berlabel eksploratif), status kelengkapan data, opsi
     broker summary, dan hipotesis forward yang dikunci.
  5. Keterbatasan (wajib, termasuk survivorship U-LONG).
  6. Kalau ada KANDIDAT FORWARD: usulan cara paper-test mulai Des 2026 (aturan persis, dicatat
     dengan `exit_engine` + `skipped_signals` atau tabel terpisah). **Jangan** mengimplementasikannya.
- Test minimal: SMA/ATR/Donchian benar pada seri contoh; tidak ada lookahead (sinyal t dipakai t+1);
  stop ATR tidak pernah turun; biaya dipotong sekali per sisi; filter likuiditas point-in-time.
- Entri `plan.md` ("Fase R5"), 10–15 baris; hasil gagal tetap dicatat.

## 4. Larangan

- ❌ Jangan menambah definisi tren, aturan masuk/keluar, atau parameter setelah melihat hasil.
  Perubahan terpaksa = amandemen bertanggal + jalankan ulang semua varian.
- ❌ Jangan memilih kombinasi dari periode cek (VAL1/VAL2).
- ❌ Jangan memakai `pnl_percent` lama, baris `SIMULASI`, atau Grade sebagai input.
- ❌ Jangan mengubah kode live, DB, jadwal, atau mengambil data broker dengan cara yang melanggar
  syarat layanan.

## Hasil yang dikirim balik ke sesi utama (tempel ini)

1. Hash commit amandemen (lebih awal) + hash commit hasil + path laporan.
2. Bagian A: definisi terpilih + tabel ringkas (CAGR, max DD, Calmar) vs beli-diamkan di 3 periode + lulus/gagal.
3. Bagian B: kombinasi terpilih + H1–H5 di B-VAL1 & B-VAL2 + vonis + "Rp18 jt jadi berapa" vs IHSG.
4. Bagian C: ringkasan kuintil aliran asing, tanggal data yang bolong, penyebab KSEI 1 snapshot,
   hipotesis forward yang dikunci.
5. Hasil test.

## Amandemen terkunci R5 (2026-12-01)

- **Definisi pasar:** tetap lima varian yang dikunci di A.2: `close > SMA200`, `SMA50 > SMA200`,
  momentum 126 hari positif, Donchian 100/50, dan gabungan minimal 2 dari 3 definisi pertama.
  Sinyal dihitung pada close `t` dan mulai berlaku pada close `t+1`; kas diuji pada 0% dan 4% per tahun;
  biaya perpindahan 0,4% per sisi.
- **Masuk saham:** tetap E1 breakout Donchian 55, E2 tren tersusun dengan syarat first-true dan SMA50
  naik 20 hari, serta E3 pemimpin return 126 hari akhir bulan dengan `close > SMA200`.
- **Keluar saham:** tetap X1 close di bawah SMA50, X2 trailing `peak close - 3 x ATR20` yang tidak turun,
  dan X3 close pada/di bawah titik terendah 20 hari; semua memakai stop bencana -15% dan filter pasar
  padam. Versi tanpa filter pasar padam hanya dilaporkan sebagai sensitivitas.
- **Periode dan universe:** tetap A-DISC 2001-2012, A-VAL1 2013-2020, A-VAL2 2021-2026-11-30;
  B-DISC 2004-2012, B-VAL1 2013-2020 pada U-LONG 58 saham, dan B-VAL2 2021-09-02-2026-11-30
  pada U-WIDE 130 saham, dengan filter likuiditas point-in-time sesuai B.4.
- **Ambang:** tetap A.5 untuk pemilihan berdasarkan Calmar dan kelulusan DD/Calmar/CAGR; tetap H1-H5
  B.6, termasuk profit factor, pembanding IHSG/universe, random control seed `20261201`, buang 5
  trade terbaik, dan max drawdown 35%.
- **Perubahan setelah membaca data:** tidak ada definisi, parameter, periode, biaya, universe, atau
  ambang baru. Seri statis IHSG dan 58 saham tersedia; data asing/KSEI tetap hanya dianalisis deskriptif
  sesuai C.1-C.2; broker summary tetap tidak dicari atau di-scrape.

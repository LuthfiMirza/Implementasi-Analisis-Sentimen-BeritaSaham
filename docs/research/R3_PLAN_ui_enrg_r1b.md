# R3 — Perbaikan Tampilan Laporan, Cek Sinyal ENRG, & R1-B (Uji GABUNGAN 2021–2025) — Plan Eksekusi

> **Status**: PLAN — siap dieksekusi oleh sesi Claude terpisah. Ditulis 30 Nov 2026.
> **Persetujuan user**: Tahap 1 mengubah tampilan (Blade/controller) — disetujui (user minta
> plan lengkap untuk dieksekusi). Tahap 2 & 3 read-only (riset), kecuali menulis laporan.
> **Wajib baca dulu (urut)**:
> 1. `CLAUDE.md`
> 2. `reports/audit_r2_tahap_ab_20261130.md` (temuan yang memicu plan ini, terutama §4.3 & §6)
> 3. `docs/research/R2_PLAN_perbaikan_exit_restatement_r1b.md` §C (dasar Tahap 3)
> 4. `docs/research/R1_PLAN_gabungan_oos_2021_2025.md` (ambang H1–H6 & metodologi)
> 5. `reports/research_r1_gabungan_oos_2021_2025.md` (kenapa R1 berhenti)
>
> **Keputusan bisnis yang berlaku**: Challenge modal riil Rp18 jt **DITUNDA**. Jangan sentuh
> trade `is_real = 1`, setting `position_sizing_*`, atau aturan sinyal live.

---

## 0. Ringkasan untuk eksekutor

| Tahap | Isi | Ubah kode? | Perkiraan |
|---|---|---|---|
| **1** | Perbaiki 3 masalah tampilan `/trades/laporan` | Ya (Blade + controller, tanpa ubah data) | kecil |
| **2** | Cek apakah sinyal & trade ENRG 29 Sep–1 Okt 2026 asli atau artefak skala harga; cek skala harga semua ticker | Tidak (laporan saja) | kecil |
| **3** | R1-B: kalibrasi ke replay 15m jujur → uji GABUNGAN 2021–2025 | Tidak (riset di `quant/research_r1/`) | sedang–besar |

Kerjakan **urut 1 → 2 → 3**. Tahap 2 harus selesai sebelum Tahap 3 karena hasilnya menentukan
data mana yang dibuang/disesuaikan di Tahap 3.

Aturan umum:
- Repo: `/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app`.
- MySQL: `nc -z 127.0.0.1 3306`; kalau mati →
  `launchctl kickstart -k gui/$(id -u)/com.luthfimirza.mariadb.autostart`, pastikan
  `pgrep -fl mysqld` hanya 1 instance. Client:
  `/Applications/XAMPP/xamppfiles/bin/mysql -uroot -h127.0.0.1 sentimena_dashboard`.
  Kolom interval di `intraday_prices` harus ditulis `` `interval` ``; `stock_code` bisa ber-suffix `.JK`.
- `git status -sb` di awal; file yang sudah dirty sebelum mulai JANGAN disentuh/di-commit.
- Jangan `git add -A`. Stage eksplisit. Commit per tahap, push ke `origin main`.
- Jangan pernah mengirim Telegram. Jangan menjalankan command terjadwal yang punya efek samping.
- Jangan menimpa kolom lama `trades` maupun kolom `honest_*` yang sudah terisi (kecuali Tahap 2
  menemukan alasan kuat — lihat 2.4, dan itu harus lewat command yang sudah ada).

---

## Tahap 1 — Perbaiki tampilan `/trades/laporan`

File: `resources/views/trades/laporan.blade.php`, `app/Http/Controllers/TradeController.php`
(method `laporan()` sekitar baris 711–890, helper `buildHonestCardSummary` /
`buildHonestStrategyComparison`, dan helper yang membangun `$portfolioReport`).

### 1.1 Halaman melebar ke samping (overflow)
- Penyebab: baris ~51, `<code ...>reports/audit_r1_dan_pnl_forward_20261130.md` **tidak punya
  `</code>`**, dan path panjang tidak bisa patah baris. Di jendela 898 px, lebar konten jadi
  1.351 px dan tabel "Tercatat vs Jujur" terpotong di kanan.
- Perbaikan:
  - tutup tag `</code>`;
  - beri kelas `break-all` pada kedua `<code>` di banner;
  - beri `min-w-0` pada `<div>` pembungkus teks di dalam banner flex;
  - bungkus tabel audit "Tercatat vs Jujur" dengan `<div class="overflow-x-auto">` supaya di layar
    sempit tabelnya yang di-scroll, bukan seluruh halaman.
- Kriteria selesai: di lebar 375 px, 768 px, dan 1280 px,
  `document.documentElement.scrollWidth <= document.documentElement.clientWidth`.

### 1.2 Kartu "Total Equity" masih angka lama
- Sekarang kartu kiri atas menampilkan, misalnya, "Total Equity (GABUNGAN (resmi))
  Rp201.788.511 (+1.917,89%)". Angka ini berasal dari `pnl_percent` lama, mencampur backtest
  `SIMULASI` dan forward yang menggelembung.
- Perbaikan (tanpa menghapus fitur yang ada):
  - Tambahkan ke `$portfolioReport` versi **jujur** untuk trade forward paper
    (`is_real=0`, bukan `SIMULASI`, `honest_method='exit_engine_v1_15m'`). Ekuitas awal
    Rp10.000.000, setiap trade menyumbang `position_value × honest_pnl_percent_net / 100` pada
    tanggal `honest_exit_at`. Kurva harian dibuat dengan cara yang sama seperti kurva lama.
  - Kartu utama menampilkan **ekuitas jujur forward** sebagai angka besar. Warnanya mengikuti
    tanda (hijau kalau naik, merah/rose kalau turun), dengan label "Forward jujur (setelah biaya)".
  - Angka lama tetap ditampilkan di bawahnya, kecil, warna netral (slate), berlabel
    "angka lama (termasuk backtest, sebelum restatement): RpX (+Y%)".
  - Toggle range (1W/1M/3M/YTD/1Y/All) dan mini chart memakai seri jujur. Kalau seri jujur kosong
    (misalnya di test), kembali ke perilaku lama tanpa error.
- Tabel "Total Equity Return" (harian, kartu tengah) juga diberi kolom/seri jujur atau label
  "lama" yang jelas. Pilih yang paling sederhana, tapi **jangan biarkan angka lama tanpa label**.

### 1.3 Statistik lama bercampur tanpa label
Di blok statistik yang sama, beberapa angka masih dari kolom lama:
- "Realized Gain / Realized Loss" (sekitar baris 297),
- "≈ N episode independen (X% WR)" (sekitar baris 443),
- "Avg R:R" (sekitar baris 470–472).

Perbaikan: untuk masing-masing, pilih salah satu:
(a) hitung versi jujur dari kolom `honest_*` dengan label "Jujur", atau
(b) beri label kecil "angka lama" dan warna netral.
Episode independen: kalau dihitung ulang, pakai `groupIntoEpisodes()` yang sama dengan
`honest_pnl_percent_net` sebagai penentu menang/kalah. Tulis pilihannya di commit message.

### 1.4 Test & verifikasi
- Update/tambah feature test (pola `tests/Feature/TradeLaporanMfeTest.php` /
  `RestateHonestPnlCommandTest.php`):
  - kartu equity menampilkan label "Forward jujur" ketika ada trade dengan `honest_*`;
  - angka lama tetap muncul dengan label "angka lama";
  - halaman tetap 200 kalau tidak ada data `honest_*` sama sekali.
- `vendor/bin/pint` untuk file PHP yang diubah, `npm run build` kalau ada perubahan JS/CSS.
- `php artisan test` (suite penuh) harus hijau.
- Verifikasi di browser: jalankan server (`php artisan serve` atau preview), login akun utama
  `luthfimirza2004@gmail.com` (user akan memberi password sendiri; **jangan menyimpan password
  di file mana pun**), buka `/trades/laporan` dan `/trades/laporan?scope=all`. Cek ketiga lebar
  layar di 1.1, dan pastikan tidak ada error di console.
- Commit: `fix(laporan): honest equity card, label legacy stats, fix banner overflow`.
- Entri `plan.md` ("Fase R3-1"), 3–6 baris.

---

## Tahap 2 — Cek sinyal ENRG & skala harga (read-only)

### 2.1 Fakta yang sudah diketahui (dari audit)
- Trade #736 (entry 29 Sep, Rp978,41), #737 (30 Sep, Rp996,88), #738 (1 Okt, Rp1.041,18) dicatat
  dengan **skala harga yang sudah disesuaikan**, sedangkan bar 15m hari itu ~Rp1.340–1.445
  (**skala mentah**). Rasionya sekitar 1,354×. Ketiganya sudah `honest_method='price_scale_mismatch'`.
- Di `stock_prices` (source `yahoo_history_incremental`), close ENRG **28/29 Sep = 1.325**, lalu
  **30 Sep = 996,88**. Itu terlihat seperti turun 25% dalam sehari, padahal kemungkinan cuma
  pergantian skala. Bar 15m menunjukkan harga 30 Sep masih Rp1.310–1.350.
- Pengecekan kualitas data R1 (`load_data.py`) hanya menandai lompatan |ret| > 35%, jadi lompatan
  ini **lolos**.

### 2.2 Yang harus dijawab
1. **Aksi korporasi apa** yang terjadi di ENRG sekitar akhir Sep – awal Okt 2026 (rights issue /
   HMETD, stock split, dll), dan apa rasionya? Sumber: ambil `ENRG.JK` via `yfinance`
   (`actions`/`splits`/`dividends`, serta `history(auto_adjust=False)` vs `auto_adjust=True`),
   dan bandingkan dengan bar 15m `intraday_prices`. Kalau sumber tidak memberi jawaban pasti,
   tulis "tidak dapat dipastikan" beserta buktinya. Jangan menebak.
2. **Apakah trigger GABUNGAN ENRG 29 Sep / 30 Sep / 1 Okt asli?** Hitung `ret_2d` dan `dd_20d`
   dengan **satu skala yang konsisten** (semuanya mentah, atau semuanya disesuaikan). Kalau
   dengan skala konsisten trigger-nya tidak menyala, berarti sinyal itu **artefak data**.
3. **Ticker lain dengan masalah serupa.** Untuk setiap ticker di `stock_prices` (130 ticker,
   2021-09-02 s/d 2026-11-30), cari lompatan skala:
   - |ret harian| ≥ **15%** yang **tidak** didukung bar 15m (kalau bar 15m ada untuk tanggal itu:
     close 15m terakhir vs close harian beda > 10%), atau
   - rasio `close[t]/close[t-1]` mendekati rasio aksi korporasi yang dikenal (split 2:1, 5:1, 10:1,
     1:2, dst., toleransi ±3%).
   Laporkan daftar tanggal & ticker yang dicurigai, termasuk yang ada di universe U1
   (`BUMI, DEWA, BRPT, SMGR, ESSA, UNVR, PTRO, ENRG, RAJA, INET, PSAB`).
4. **Apakah ada trade forward lain yang terdampak?** Cek semua trade `is_real=0` non-SIMULASI
   yang tanggal entry-nya dekat dengan lompatan di poin 3.

### 2.3 Output Tahap 2
- `reports/data_check_enrg_price_scale_20261201.md`, berisi:
  - jawaban 2.2 no. 1–4;
  - tabel lompatan skala yang dicurigai (ticker, tanggal, ret harian, bukti 15m, dugaan aksi
    korporasi);
  - **daftar penyesuaian yang WAJIB dipakai Tahap 3**: per ticker, tanggal, faktor, arah. Semua
    penyesuaian dilakukan di cache riset, **bukan** di DB.
- Simpan daftar penyesuaian dalam bentuk mesin juga: `quant/research_r1/price_adjustments.json`
  (format: `[{"ticker":"ENRG","before_date":"2026-09-30","factor":1.354,"reason":"..."}]`).

### 2.4 Larangan Tahap 2
- ❌ Jangan ubah `stock_prices`, `intraday_prices`, atau `trades`.
- ❌ Jangan ubah `honest_*` ENRG. Kalau ternyata sinyalnya artefak, **cukup dilaporkan**; keputusan
  menghapus/menandai trade itu milik user.
- Commit: `research(data): ENRG price-scale & corporate action check`.

---

## Tahap 3 — R1-B: uji GABUNGAN 2021–2025 dengan kalibrasi jujur

Dasar: plan R1 (`docs/research/R1_PLAN_gabungan_oos_2021_2025.md`) dan R2 §C. Kode yang sudah
ada: `quant/research_r1/{load_data,rules,portfolio,calibrate,test_rules}.py`. Mesin exit live:
`quant/drawdown_bounce_tracker/exit_engine.py::evaluate_exit` (**wajib dipakai, jangan diduplikasi**).

### 3.0 Tulis amandemen dulu (sebelum menjalankan apa pun)
Tambahkan di **akhir** `docs/research/R1_PLAN_gabungan_oos_2021_2025.md` bagian
`## Amandemen R1-B (tanggal hari ini)` yang berisi A1–A4 di bawah. **Commit amandemen ini
dulu**, sebelum ada hasil (bukti bahwa aturan dikunci sebelum melihat data). Jangan ubah isi lama.

### 3.1 A1 — Ground truth kalibrasi
- Sinyal: **semua** sinyal detektor di `quant/drawdown_bounce_tracker/tracker.sqlite3` tabel
  `signals` (kolom `ticker, trigger_date, entry_date, entry_price, signal_type`), entry
  **2026-08-26 s/d 2026-11-27** (rentang yang punya bar 15m).
- Keluarkan sinyal yang terdampak lompatan skala (daftar Tahap 2) dan catat jumlahnya.
- Aturan portofolio live saat itu: **maks 3 posisi terbuka per ticker** (strategi GABUNGAN). Sinyal
  ke-4 dan seterusnya pada ticker yang sama dilewati. Laporkan juga versi "semua sinyal".
- Exit: `exit_engine.evaluate_exit(bars_15m, entry_date, entry_price, "GABUNGAN", max_hold_days=10)`.
  Catatan: di data live tidak ada exit `time_target`. Tetap pakai cap 10 hari supaya replay
  berhenti; laporkan berapa yang kena cap.
- Hasilnya adalah **ground truth per sinyal** (return kotor). Sanity check: untuk sinyal yang juga
  ada di `trades` dengan `honest_method='exit_engine_v1_15m'`, return harus sama dengan
  `honest_pnl_percent` (selisih ≤ 0,01 pp). Kalau tidak sama → berhenti dan cari tahu kenapa.

### 3.2 A2 — Aturan stop loss di simulator harian (dipilih lewat kalibrasi, dikunci sekarang)
Live: SL kena kalau **close bar 15m ≤ entry × 0,965**. Bar harian tidak bisa meniru persis.
Uji tiga aturan harian di periode kalibrasi, terhadap ground truth 3.1:
- `D-low`: keluar di `min(open, SL)` bila `low ≤ SL` (aturan R1 lama, terbukti terlalu keras).
- `D-close`: keluar di `close` bila `close ≤ SL`.
- `D-mid`: keluar di `SL × 0,99` bila `low ≤ SL × 0,99`.

Trailing stop harian, untuk ketiga varian sama: aktif bila puncak (dari `high` hari-hari
**sebelumnya**) ≥ entry × 1,02; keluar di `min(open, puncak × 0,98)` bila `low ≤ puncak × 0,98`;
urutan di dalam hari: SL dulu, lalu TS. Time cap 10 hari bursa, close hari ke-10.

**Kriteria pilih (dikunci):** korelasi return per sinyal vs ground truth **≥ 0,60**, selisih
rata-rata **≤ 0,5 pp**, kecocokan arah (untung/rugi) **≥ 70%**. Dari yang lolos, pilih korelasi
tertinggi sebagai **E-main**. Dua lainnya dilaporkan sebagai batas atas/bawah.
**Kalau tidak ada yang lolos: BERHENTI**, tulis laporan kalibrasi, jangan lanjut ke 2021–2025.

### 3.3 A3 — Data harga
- Pakai `stock_prices` source `yahoo_history_incremental` seperti R1, **ditambah** penyesuaian dari
  `quant/research_r1/price_adjustments.json` (Tahap 2).
- Tambahkan ke `load_data.py` pengecekan lompatan |ret| ≥ 15% yang tercetak di laporan (tidak
  otomatis dibuang; hanya yang ada di daftar penyesuaian yang disesuaikan).

### 3.4 A4 — Hal lain yang tetap sama
- Ambang **H1–H6 tidak berubah** (R1 §2). Vonis: KUAT / LAYAK DENGAN CATATAN / TIDAK LAYAK.
- Biaya utama 0,8% round-trip; sensitivitas 0,4% dan 1,2%.
- Akun Rp18 jt, 3 slot × Rp6 jt, lot 100 lembar, cek kas, maks 1 posisi per ticker (aturan
  akun, beda dari aturan paper "maks 3"), prioritas sinyal deterministik (R1 §5.5).
- Universe U1 & U2 (R1 §4), filter likuiditas point-in-time Rp100 miliar (sensitivitas Rp20 miliar).
- Pembanding beli-diamkan, IHSG (`data/stocks/IHSG.csv` sampai 2026-07-31; cukup untuk
  2021–2025), entry acak 200× per trade, seed `20261201`, bootstrap 10.000.
- Sensitivitas R1 §7: **untuk kestabilan, bukan memilih parameter**.

### 3.5 Jalankan
1. Unit test: tambah test untuk A1 (aturan maks 3 per ticker), A2 (ketiga aturan SL harian), A3
   (penyesuaian harga diterapkan). `python3 -m pytest quant/research_r1/ -q` hijau.
2. `calibrate.py` versi R1-B → `output/research_r1/calibration_r1b_summary.json` + tabel 20 selisih
   terbesar.
3. Kalau lolos → uji utama 2021-09-02 s/d 2025-11-28 (R1 §6.2–6.4) → pembanding → sensitivitas.
4. Grafik ekuitas akun U1 & U2 vs IHSG → `output/research_r1/r1b_equity_*.png`.

### 3.6 Laporan
`reports/research_r1b_gabungan_oos_2021_2025.md` (laporan R1 lama tetap ada), urutan isi:
1. **Vonis** + tabel H1–H6 (lulus/gagal + angka).
2. **Ringkasan awam 5 kalimat**: Rp18 jt jadi berapa, drawdown terburuk (Rp), tahun terburuk,
   dibanding IHSG, dan apa artinya untuk challenge.
3. Kalibrasi R1-B (A1/A2): aturan yang dipilih + angka.
4. Tabel utama U1 & U2: per tahun, per ticker, per kluster, per tipe sinyal; sinyal dilewati per alasan.
5. Pembanding. 6. Sensitivitas. 7. Keterbatasan (wajib: bar harian vs 15m, bias seleksi U1,
   survivorship U2, penyesuaian harga dari Tahap 2). 8. Implikasi challenge.
9. Cara reproduksi.

Entri `plan.md` ("Fase R1-B") 10–15 baris; hasil gagal tetap dicatat apa adanya.
Commit: `research(r1b): honest-15m calibration + GABUNGAN 2021-2025 OOS`.

### 3.7 Larangan Tahap 3
- ❌ Jangan ubah ambang H1–H6, aturan trigger, konstanta exit, universe, atau periode setelah
  melihat hasil. Perubahan terpaksa = amandemen bertanggal baru + jalankan ulang **semua** varian.
- ❌ Jangan memilih parameter "terbaik" dari sensitivitas; jangan menambah filter baru.
- ❌ Jangan memakai Grade A+/A/B/C, baris `SIMULASI`, atau kolom `pnl_percent` lama sebagai input.
- ❌ Jangan commit cache harga (`quant/research_r1/cache/`).

---

## Hasil yang dikirim balik ke sesi utama (tempel ini)

**Tahap 1**
- Hash commit, daftar file diubah, hasil `php artisan test`.
- Teks kartu Total Equity sesudah perubahan (angka jujur + angka lama berlabel).
- Hasil cek overflow: `scrollWidth` vs `clientWidth` di 375 / 768 / 1280 px.

**Tahap 2**
- Hash commit, jawaban singkat 2.2 no. 1–4 (aksi korporasi ENRG, sinyal asli/artefak, daftar
  ticker lain yang dicurigai, trade lain yang terdampak), isi `price_adjustments.json`.

**Tahap 3**
- Hash commit amandemen (harus **sebelum** commit hasil) + hash commit hasil.
- Kalibrasi: aturan SL harian terpilih + korelasi / selisih rata-rata / kecocokan arah ketiga varian.
- Vonis, tabel H1–H6, ringkasan awam 5 kalimat.
- Kalau berhenti di kalibrasi: alasan + angka, tanpa vonis.

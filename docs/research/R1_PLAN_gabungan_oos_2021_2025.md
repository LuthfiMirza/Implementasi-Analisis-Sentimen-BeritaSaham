# R1 — Uji GABUNGAN di Data 2021–2025 (Plan Eksekusi Lengkap)

> **Status**: PLAN — siap dieksekusi oleh sesi Claude terpisah. Ditulis 30 Nov 2026.
> **Pemilik keputusan**: user (Luthfi). Sesi eksekutor TIDAK boleh mengubah kode produksi,
> database, jadwal scheduler, atau trade apa pun. Riset ini **read-only** terhadap sistem live.
>
> **Konteks keputusan user (30 Nov 2026)**:
> - Challenge modal riil **Rp18.000.000** mulai **1 Desember 2026** di akun
>   `luthfimirza2004@gmail.com` (riil vs paper dibedakan kolom `trades.is_real`).
> - Posisi riil AMMN & GULA di Stockbit **diselesaikan dulu** (opsi b) — challenge mulai dari kas
>   bersih Rp18 jt. Tidak ada urusannya dengan R1.
> - **R1 dikerjakan DULU sebelum uang riil masuk.** Kalau GABUNGAN gagal di 2021–2025, user harus
>   tahu sebelum challenge dimulai.

---

## 0. Ringkasan untuk eksekutor (baca ini dulu)

Tujuan: menjawab dengan jujur **"apakah aturan GABUNGAN yang sekarang live, kalau dijalankan apa
adanya (dibekukan) dengan akun Rp18 jt, biaya riil, dan batas kas, tetap profit di 2021–2025?"**

Kamu akan:
1. Membangun simulator backtest harian di `quant/research_r1/` (folder baru, file baru saja).
2. **Mengkalibrasi** simulator terhadap trade forward yang sudah tercatat (Agu–Nov 2026) supaya
   terbukti simulatornya meniru sistem live dengan benar.
3. Menjalankan uji utama di periode **2 Sep 2021 – 28 Nov 2025** pada dua universe (lihat §4).
4. Membandingkan dengan 3 pembanding (beli-diamkan, IHSG, entry acak).
5. Menulis laporan `reports/research_r1_gabungan_oos_2021_2025.md` + entri di `plan.md`, lalu
   commit & push (stage file eksplisit, JANGAN `git add -A`).

Semua ambang lulus/gagal sudah ditetapkan di §2 **sebelum** ada hasil. Jangan mengubah ambang,
aturan, universe, atau periode setelah melihat hasil. Kalau terpaksa ada perubahan (misal bug
data), catat sebagai **amandemen bertanggal** di laporan dan jalankan ULANG semua varian, bukan
cuma yang menguntungkan.

---

## 1. Kenapa R1 penting & apa yang BUKAN klaim R1

- Angka forward GABUNGAN (Agu–Nov 2026, 214 trade, PF ~3,8, rata-rata +2,8%/trade) **belum
  dipotong biaya** (`pnl_percent` ≈ selisih harga mentah, dicek 30 Nov), November sangat dominan
  (PF per bulan: Sep 2,2 / Okt 2,0 / Nov 4,2), dan posisinya tumpuk (DEWA dibeli 30× dalam 3,5
  bulan) karena simulasi paper membuka Rp10 jt per sinyal tanpa cek kas.
- Aturan exit (SL −3,5%, trailing 2% aktif setelah +2%) disetel di data Des 2025–Nov 2026 →
  **2021–2025 adalah data baru untuk mesin exit.**
- ⚠️ **TAPI universe 11 saham dipilih lewat screening yang MEMAKAI histori 2021–2026** (lihat
  komentar `detect_signal.py` baris 54–133: Fase AY/BB/BK/CH/DU, "5 tahun histori", "sejak
  2024"). Jadi uji di universe 11 saham itu **tidak bebas bias seleksi**. Karena itu R1 WAJIB
  menjalankan juga **universe luas** (U2, §4) yang tidak dipilih berdasarkan hasil. Kesimpulan
  "kuat" hanya boleh diambil kalau U2 juga lulus (lihat §2).
- R1 TIDAK mencari aturan baru, TIDAK mengoptimasi parameter. Grid sensitivitas di §7 hanya untuk
  melihat **kestabilan**, bukan memilih parameter terbaik.

---

## 2. Hipotesis & ambang lulus (DIKUNCI — jangan diubah setelah ada hasil)

Semua metrik **setelah biaya** (§5.6), di simulasi akun Rp18 jt (§5.5), periode utama
**2021-09-02 s/d 2025-11-28**.

| ID | Hipotesis | Lulus jika |
|---|---|---|
| **H1** | GABUNGAN profit setelah biaya di U1 (11 saham) | PF ≥ **1,5** DAN total return > 0 |
| **H2** | Tidak bergantung pada satu tahun bagus | Tidak ada tahun kalender (2022, 2023, 2024, 2025-s/d-Nov) dengan return akun < **−10%**; minimal **3 dari 4** tahun penuh return > 0. (2021 hanya Sep–Des: dilaporkan, tidak dinilai.) |
| **H3** | Trigger punya nilai tambah, bukan cuma mesin exit | Rata-rata return/trade GABUNGAN > rata-rata **entry acak** (§6.3) dengan selisih ≥ **+0,5 pp** DAN bootstrap CI95 selisihnya > 0 |
| **H4** | Mengalahkan pasif | Return akun GABUNGAN > **IHSG** periode sama DAN rata-rata/trade > **beli-diamkan** saham yang sama di jendela yang sama |
| **H5** | Tidak bergantung pada pemilihan saham | Di **U2** (universe luas): PF ≥ **1,3** DAN total return > 0 |
| **H6** | Risiko masih wajar untuk akun kecil | Max drawdown akun ≤ **25%**; runtun kalah terpanjang dilaporkan |

**Vonis akhir (ditulis di laporan, pilih satu):**
- **KUAT** — H1, H2, H3, H4, H5 lulus, H6 lulus.
- **LAYAK DENGAN CATATAN** — H1 & H2 lulus, H6 lulus, tapi salah satu dari H3/H4/H5 gagal.
  Challenge boleh jalan dengan ukuran kecil, catatan risikonya ditulis eksplisit.
- **TIDAK LAYAK** — H1 atau H2 atau H6 gagal. Rekomendasi: challenge Rp18 jt DITUNDA.

Minimum sampel: kalau total trade terambil di U1 < **40**, laporan wajib berlabel
**"BELUM CUKUP DATA"** dan vonis maksimal "LAYAK DENGAN CATATAN".

---

## 3. Data

### 3.1 Harga harian saham
- Sumber utama: MySQL `sentimena_dashboard.stock_prices` (MariaDB XAMPP, `127.0.0.1:3306`,
  user `root`, tanpa password). Join ke `stocks` via `stock_id` → `stocks.code`.
  - Kolom: `price_date, open, high, low, close, volume, source`.
  - **WAJIB** `WHERE source <> 'seed'` (baris `seed` = data sintetis lama, lihat CLAUDE.md).
    Saat ini hanya `yahoo_history_incremental` (124.492 baris) + `NULL` (17.231 baris). Cek dulu
    apa isi baris `source IS NULL` sebelum memakainya; kalau ragu, pakai hanya
    `yahoo_history_incremental` dan laporkan.
  - Cakupan: 130 ticker, 2021-09-02 s/d 2026-11-30. 11 ticker GABUNGAN lengkap sejak 2021-09-02,
    **kecuali INET mulai 2023-07-24** (IPO) — INET hanya diuji sejak ada data + 20 hari warm-up.
- Cek MySQL hidup dulu: `nc -z 127.0.0.1 3306`. Kalau mati:
  `launchctl kickstart -k gui/$(id -u)/com.luthfimirza.mariadb.autostart` (lihat CLAUDE.md;
  jangan pakai `nohup`, cek `pgrep -fl mysqld` hanya 1 instance).
- Ekspor sekali ke `quant/research_r1/cache/prices_daily.parquet` (atau CSV) supaya run berikutnya
  tidak query DB berulang. Folder `cache/` masukkan ke `.gitignore` lokal folder itu.
- Harga yang dipakai = **Close MENTAH** (bukan adjusted), sama seperti `detect_signal.py` Fase BK.

### 3.2 IHSG
- `data/stocks/IHSG.csv` (header `Date,Adj Close,Close,High,Low,Open,Volume`) hanya sampai
  2026-07-31. Untuk 2021–2025 itu cukup. Untuk kalibrasi Agu–Nov 2026, ambil `^JKSE` via
  `yfinance` (terpasang: yfinance 1.2.0, pandas 2.3.3, `/usr/bin/python3`) dan simpan ke cache.
- IHSG di R1 hanya untuk pembanding & konteks — **bukan** syarat trigger (dihapus sejak Fase AW).

### 3.3 Trade forward untuk kalibrasi
- Tabel `trades`, filter: `strategy_label='gabungan' AND status='closed' AND notes NOT LIKE
  'SIMULASI%'` (≈214 baris, entry 2026-08-12 s/d 2026-11-30). Kolom penting: `ticker,
  entry_date, entry_price, exit_date, exit_price, result, pnl_percent, holding_days`.
- Baris `notes LIKE 'SIMULASI%'` = backtest lama → JANGAN dipakai di R1 sama sekali.

### 3.4 Pemeriksaan kualitas data (wajib, sebelum simulasi)
Untuk tiap ticker, laporkan di lampiran laporan:
- jumlah hari bursa, hari hilang (gap > 5 hari kalender di luar libur),
- baris dengan `high < low`, `close` di luar `[low, high]`, `volume = 0`, harga ≤ 0,
- lonjakan harian |ret| > 35% (calon stock split / corporate action — IDX auto-reject ±35% di
  saham >Rp5.000 dan lebih besar di saham murah, jadi lonjakan sebesar itu patut dicurigai).
  Untuk tiap kandidat split: cek manual (tanggal & rasio) dan **sesuaikan harga sebelum tanggal
  split** di salinan cache (bukan di DB). Catat semua penyesuaian di laporan.

---

## 4. Universe

### U1 — Universe live (bias seleksi, tapi ini yang benar-benar diperdagangkan)
`BUMI, DEWA, BRPT, SMGR, ESSA, UNVR, PTRO, ENRG, RAJA, INET, PSAB`
(= `GABUNGAN_SCAN_TICKERS` di `quant/drawdown_bounce_tracker/detect_signal.py`).
- Leg drawdown (`dd_20d ≤ −20%`) hanya untuk `COMBINED_RULE_TICKERS` =
  `BUMI, DEWA, BRPT, ESSA, UNVR, PTRO, ENRG, RAJA, PSAB`.
- SMGR & INET: hanya leg `ret_2d`.
- TINS **tidak** ikut (dipindah ke strategi lain di Fase EY).
- Abaikan `GABUNGAN_START_DATE_BY_TICKER` (itu tanggal aktivasi live, bukan bagian aturan).

### U2 — Universe luas (kontrol bias seleksi)
- Semua ticker di `stock_prices` (130 ticker) **kecuali** ticker U1 (supaya U2 benar-benar
  independen dari seleksi) — jalankan juga varian U1+U2 sebagai info.
- Kedua leg trigger berlaku untuk semua ticker U2.
- **Filter likuiditas point-in-time** (meniru Fase CH): ticker boleh di-entry pada hari t hanya
  jika rata-rata nilai transaksi 20 hari bursa sebelum t (`close × volume`) ≥ **Rp100 miliar**.
  Laporkan juga varian ambang Rp20 miliar sebagai sensitivitas.
- ⚠️ Catat keterbatasan: daftar 130 ticker itu sendiri dikumpulkan proyek (banyak dari daftar
  "mover"/watchlist), jadi U2 juga belum sepenuhnya bebas survivorship. Sebutkan ini di laporan.

---

## 5. Aturan GABUNGAN yang dibekukan (salin persis, jangan "diperbaiki")

Sumber kebenaran: `quant/drawdown_bounce_tracker/detect_signal.py` (fungsi `fetch_recent` baris
~620–691, `detect` baris ~694–745) dan `quant/drawdown_bounce_tracker/check_trailing_stop.py`
(konstanta baris 52–60, `compute_snapshot` baris ~88–197). **Baca kedua file itu dulu** dan
pastikan spesifikasi di bawah cocok; kalau ada beda, kode yang menang — catat bedanya.

### 5.1 Indikator (per ticker, harga harian, Close mentah)
- `ret_2d[t] = close[t] / close[t-2] − 1`
- `dd_20d[t] = close[t] / max(close[t-19..t]) − 1` (rolling 20 termasuk hari t)
- Warm-up: abaikan 20 hari bursa pertama tiap ticker.

### 5.2 Trigger (dicek di penutupan hari t)
- `ret2d_hit = ret_2d[t] ≤ −0,05`
- `dd_hit = (ticker ∈ COMBINED_RULE_TICKERS) AND dd_20d[t] ≤ −0,20`
- Sinyal jika `ret2d_hit OR dd_hit`. Tipe: `ganda` / `ret2d` / `drawdown` (laporkan per tipe).
- Catatan: `dd_hit` bisa menyala berhari-hari berturut-turut selama saham masih jauh di bawah
  puncak 20 hari → banyak sinyal beruntun. Itu perilaku asli; penanganannya lewat aturan
  portofolio §5.5 (1 posisi per ticker), bukan dengan mengubah trigger.

### 5.3 Entry
- Harga entry = **Close hari bursa BERIKUTNYA** setelah hari trigger (t+1). Bukan Close hari t.
- Tanggal entry = t+1.

### 5.4 Exit (mesin exit live, diterjemahkan ke data harian)
Konstanta live: `STOP = entry × 0,965` (−3,5%), `TS_ACTIVATION = entry × 1,02`,
`PULLBACK = 2%`, `TARGET_HOLD_DAYS = 10` hari bursa.

Live memakai bar 15 menit; R1 hanya punya bar harian untuk 2021–2025. Simulasi per hari bursa
d = t+2, t+3, … (hari entry TIDAK dihitung untuk puncak — Fase BW):

1. `peak` awal = entry price. Puncak hanya diperbarui dari `high` hari-hari SESUDAH hari entry.
2. Di hari d, urutan pemeriksaan **konservatif** (anggap skenario terburuk dalam satu hari):
   a. **Stop loss**: jika `low[d] ≤ STOP` → keluar di `STOP` (jika `open[d] < STOP`, keluar di
      `open[d]` — gap down). Hasil: `stop_loss`.
   b. Jika belum stop: hitung `peak_candidate = max(peak, high[d])`.
   c. **Trailing stop**: aktif hanya jika `peak ≥ TS_ACTIVATION` (pakai `peak` dari hari-hari
      SEBELUM d, bukan `high[d]`, supaya tidak memakai info intraday yang urutannya tidak
      diketahui). Jika aktif dan `low[d] ≤ peak × (1 − 0,02)` → keluar di `peak × 0,98` (jika
      `open[d]` sudah di bawahnya, keluar di `open[d]`). Hasil: `trailing_stop`.
   d. Update `peak = peak_candidate`.
   e. Jika belum keluar dan close[d] menandai hari bursa ke-10 sejak entry → keluar di
      `close[d]`. Hasil: `time_target`.
3. Kalau data habis sebelum exit (akhir periode) → tutup di close terakhir, tandai `end_of_data`.

Varian exit WAJIB dilaporkan berdampingan (bukan untuk memilih yang terbaik):
- **E-main**: aturan di atas (dengan time target 10 hari).
- **E-notime**: tanpa time target (catatan: di forward live tidak ada exit `time_target`
  tercatat — rata-rata hold 3,4 hari — jadi bandingkan mana yang lebih mirip saat kalibrasi §6.1;
  yang lebih mirip menjadi E-main, putuskan **sebelum** menjalankan periode 2021–2025).
- **E-optimistic**: urutan intraday dibalik (trailing/peak dulu, baru stop) — hanya untuk
  menunjukkan rentang ketidakpastian akibat data harian.

### 5.5 Simulasi akun Rp18 jt (aturan portofolio)
- Modal awal **Rp18.000.000**, kas dilacak harian, tanpa margin, tanpa compounding di ukuran slot
  (varian compounding dilaporkan terpisah sebagai info).
- Maksimal **3 posisi terbuka** bersamaan; target **Rp6.000.000 per posisi**.
- Jumlah lembar = `floor(min(6.000.000, kas_tersedia) / (entry_price × 100)) × 100` (lot IDX =
  100 lembar). Kalau < 1 lot → sinyal dilewati (`skip_cash`).
- **Maksimal 1 posisi per ticker** — sinyal ticker yang masih terbuka → `skip_same_ticker`.
- Kalau ada lebih banyak sinyal di satu hari daripada slot kosong: urutkan prioritas
  **deterministik** — (1) tipe `ganda` dulu, (2) `ret_2d` paling negatif, (3) kode ticker
  alfabetis. Sisanya `skip_slots_full`.
- Varian **cluster cap = 1** (maks 1 posisi per kluster konglomerasi) dilaporkan sebagai varian
  tambahan, BUKAN aturan utama (belum divalidasi jujur — itu R3). Peta kluster: salin dict
  `CLUSTERS` dari `quant/drawdown_bounce_tracker/research_ff1_sizing_breadth_cluster.py`
  (BAKRIE: BUMI/DEWA/ENRG/BRMS; BARITO: BRPT/BREN/CUAN/TPIA; PTRO: BARITO_ENERGY;
  RAJA: HAPSORO_ENERGY; dst.; ticker lain = kluster sendiri).
- Jangan pakai Grade A+/A/B/C di R1 (grade dibuat dari data yang sama → bocor; itu R3).

### 5.6 Biaya
- **Utama**: 0,8% round-trip (sesuai `PROTOCOL.md`), dibebankan 0,4% saat beli + 0,4% saat jual
  dari nilai transaksi (sudah termasuk perkiraan slippage).
- **Sensitivitas**: 0,4% (fee Stockbit kira-kira tanpa slippage) dan 1,2% (slippage buruk).
- Return per trade net = `(exit/entry − 1) − biaya`.

---

## 6. Langkah eksekusi (urut)

### 6.0 Persiapan
```
cd "/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app"
git status -sb            # catat file yang sudah dirty sebelum mulai; JANGAN disentuh
mkdir -p quant/research_r1/cache
```
Struktur file baru:
```
quant/research_r1/
  README.md                 # cara run ulang, 1 halaman
  load_data.py              # ekspor DB -> cache, cek kualitas data (§3.4)
  rules.py                  # indikator, trigger, exit — murni fungsi, tanpa I/O
  portfolio.py              # simulasi akun Rp18 jt (§5.5)
  benchmarks.py             # beli-diamkan, IHSG, entry acak (§6.3)
  calibrate.py              # §6.1
  run_r1.py                 # §6.2 + §7, tulis hasil ke output/research_r1/
  test_rules.py             # unit test kecil untuk rules.py & portfolio.py
```
Output angka ke `output/research_r1/` (CSV/JSON). Laporan ke `reports/`.

### 6.1 Kalibrasi simulator (WAJIB lulus sebelum lanjut)
Jalankan `rules.py` (trigger + entry + exit E-main & E-notime, **tanpa** aturan portofolio, tanpa
biaya) pada U1 untuk periode **2026-08-12 s/d 2026-11-27**, lalu cocokkan dengan trade forward
di DB (§3.3) per `(ticker, entry_date)`:
- **Kecocokan sinyal**: ≥ **85%** trade DB punya pasangan sinyal di simulator, dan ≥ 85% sinyal
  simulator ada di DB. (Sebagian beda wajar: ticker yang aktif belakangan per
  `GABUNGAN_START_DATE_BY_TICKER`, hari job terlewat saat Mac tidur — jelaskan tiap selisih.)
- **Harga entry**: median |selisih| ≤ 1%.
- **Exit**: korelasi `pnl_percent` DB vs simulator ≥ **0,7**; kecocokan arah (untung/rugi) ≥ 80%.
  Exit live memakai bar 15 menit, jadi beda kecil wajar — laporkan tabel 20 selisih terbesar.
- Pilih E-main vs E-notime berdasarkan mana yang lebih cocok di sini, **kunci pilihannya**, tulis
  di laporan, baru lanjut ke 6.2.
- Kalau kalibrasi GAGAL: berhenti, laporkan penyebab, jangan lanjut ke 2021–2025. Kirim laporan
  kalibrasi saja ke user.

### 6.2 Uji utama 2021–2025
Untuk U1 dan U2 masing-masing, periode **2021-09-02 s/d 2025-11-28** (sinyal yang trigger setelah
2025-11-28 diabaikan; posisi yang masih terbuka ditutup sesuai aturan pakai data sampai Des 2025
bila ada, kalau tidak `end_of_data`):
1. Daftar semua sinyal mentah (sebelum aturan portofolio): jumlah, per tipe, per ticker, per tahun.
2. Statistik per-trade mentah (semua sinyal, posisi independen, biaya 0,8%).
3. Simulasi akun Rp18 jt (§5.5) → kurva ekuitas harian.
4. Episode independen: kelompokkan sinyal ticker yang sama dengan jeda < 15 hari kalender jadi 1
   episode (seperti Fase AY); laporkan statistik per episode juga.

### 6.3 Pembanding (untuk H3 & H4)
- **Beli-diamkan**: untuk tiap trade terambil, return beli di entry yang sama dan jual di
  tanggal exit yang sama, biaya sama. (Bandingkan juga dengan tahan 10 hari bursa tetap.)
- **IHSG**: return IHSG dari tanggal awal ke akhir periode + per tahun; juga return IHSG di
  jendela tiap trade.
- **Entry acak** (kontrol utama H3): untuk tiap trade terambil, ambil 200 tanggal entry acak di
  ticker yang sama dalam tahun yang sama (tanpa trigger), jalankan mesin exit yang SAMA dan biaya
  sama. Seed acak tetap (`numpy.random.default_rng(20261201)`). Bootstrap CI95 selisih rata-rata
  GABUNGAN − acak (10.000 resample).

### 6.4 Metrik wajib (untuk tiap universe × varian)
- Jumlah trade, win rate, rata-rata & **median** return/trade net, PF, expectancy (Rp/trade).
- Akun: return total, CAGR, **max drawdown** (Rp & %), Calmar, rasio Sharpe harian (rf = 0),
  runtun kalah terpanjang, waktu terlama di bawah puncak (hari).
- Rata-rata hold (hari bursa), distribusi hasil exit (`stop_loss/trailing_stop/time_target/...`).
- Jumlah sinyal dilewati per alasan (`skip_cash/skip_slots_full/skip_same_ticker/skip_cluster`).
- Breakdown: **per tahun**, **per ticker**, **per kluster**, **per tipe sinyal**.
- Konsentrasi: % profit dari 3 ticker teratas & dari 5 trade terbaik.

---

## 7. Sensitivitas (hanya untuk kestabilan — DILARANG dipakai memilih parameter)

Jalankan di U1, E-main, akun Rp18 jt; tabel berdampingan:
| Dimensi | Nilai |
|---|---|
| Biaya round-trip | 0,4% / **0,8%** / 1,2% |
| Stop loss | −3,0% / **−3,5%** / −4,0% |
| Pullback trailing | 1,5% / **2,0%** / 2,5% |
| Aktivasi trailing | +1,0% / **+2,0%** / +3,0% |
| Jumlah slot | 2 × Rp9 jt / **3 × Rp6 jt** / 4 × Rp4,5 jt |
| Cluster cap | **off** / 1 |

Strategi disebut "stabil" kalau PF tetap ≥ 1,2 di **semua** sel (satu dimensi diubah, sisanya
default). Kalau PF hanya bagus di nilai default dan jatuh di tetangganya → tulis **"rapuh"**.

---

## 8. Laporan (format output)

File: `reports/research_r1_gabungan_oos_2021_2025.md`, bahasa Indonesia, isi berurutan:
1. **Vonis** (KUAT / LAYAK DENGAN CATATAN / TIDAK LAYAK) + tabel H1–H6 lulus/gagal dengan angka.
2. Ringkasan 5 kalimat untuk user awam: berapa Rp18 jt jadi berapa, drawdown terburuk dalam Rp,
   tahun terburuk, perbandingan dengan IHSG.
3. Hasil kalibrasi (§6.1) + pilihan E-main yang dikunci.
4. Tabel utama U1 & U2 (§6.4), per tahun, per ticker, per kluster.
5. Pembanding (§6.3).
6. Sensitivitas (§7).
7. Keterbatasan (wajib): data harian vs 15 menit, bias seleksi U1, survivorship U2, penyesuaian
   split yang dilakukan, sinyal dilewati, apa pun yang menyimpang dari plan (amandemen bertanggal).
8. Implikasi untuk Challenge Rp18 jt (rekomendasi konkret: lanjut / lanjut kecil / tunda), tanpa
   mengubah aturan live.
9. Cara reproduksi (perintah persis).

Tambahan:
- Grafik kurva ekuitas akun U1 & U2 vs IHSG (PNG di `output/research_r1/`), dirujuk dari laporan.
- Entri baru di `plan.md` bagian "Fase Aktif Terkini": judul **"Fase R1 — Uji GABUNGAN
  2021–2025 (OOS mesin exit, Rp18 jt)"**, ringkas 10–15 baris + link laporan. Hasil gagal tetap
  dicatat apa adanya.

---

## 9. Larangan & batasan (untuk eksekutor)

- ❌ Jangan ubah `detect_signal.py`, `check_trailing_stop.py`, command Laravel, `routes/console.php`,
  tabel `trades`, `system_settings`, atau file live apa pun. R1 murni folder baru + laporan.
- ❌ Jangan memakai baris `trades` berlabel `SIMULASI` atau Grade A+/A/B/C sebagai input.
- ❌ Jangan mencari/menambah filter baru, jangan memilih parameter terbaik dari §7.
- ❌ Jangan `git add -A`. Stage eksplisit: `quant/research_r1/*.py`, `quant/research_r1/README.md`,
  `reports/research_r1_gabungan_oos_2021_2025.md`, `plan.md`, dan file ringkas di
  `output/research_r1/` (< 1 MB; jangan commit cache harga).
- ❌ Jangan kirim pesan Telegram, jangan jalankan scheduler/command yang punya efek samping.
- ✅ Unit test minimal (`python3 -m pytest quant/research_r1/test_rules.py` atau `unittest`):
  trigger di contoh buatan, entry t+1, SL gap-down, trailing tidak aktif sebelum +2%, 1 posisi per
  ticker, pembulatan lot 100 lembar, biaya.
- ✅ Commit message diakhiri baris atribusi yang diminta sesi itu; push ke `origin main` setelah
  commit (user minta auto commit+push).

---

## 10. Estimasi kerja & titik berhenti

| Tahap | Perkiraan | Titik berhenti |
|---|---|---|
| Data + cek kualitas (§3) | kecil | Data rusak parah → laporkan, berhenti |
| Simulator + unit test (§5, §6.0) | sedang | — |
| Kalibrasi (§6.1) | kecil | **Gagal kalibrasi → berhenti**, kirim laporan kalibrasi |
| Uji utama + pembanding (§6.2–6.3) | sedang | — |
| Sensitivitas + laporan (§7–8) | sedang | — |

Hasil akhir yang dikirim balik ke sesi utama (cukup tempel ini):
1. Isi bagian **1 & 2** laporan (vonis + ringkasan awam).
2. Tabel H1–H6.
3. Hash commit + path laporan.

---

## Amandemen R1-B (30 November 2026)

> **Alasan amandemen**: Eksekusi R1 awal (`6c57f50`) berhenti di gerbang kalibrasi §6.1 karena (1) kolom `pnl_percent` lama di `trades` terbukti terdistorsi bug *hindsight peak* dan *nominal fill* (terverifikasi di `reports/audit_r1_dan_pnl_forward_20261130.md`), (2) aturan `low <= SL` harian terlalu ketat dibandingkan `Close` bar 15m live, dan (3) ditemukan lompatan skala harga parsial HMETD Yahoo Finance pada `ENRG` dan beberapa ticker U2 (`reports/data_check_enrg_price_scale_20261201.md`). Amandemen ini **dikunci dan di-commit sebelum menjalankan kalibrasi maupun uji 2021–2025**. Isi §0–§10 lama tidak diubah.

### A1 — Ground truth kalibrasi
- **Sinyal**: seluruh sinyal detektor di `quant/drawdown_bounce_tracker/tracker.sqlite3` tabel `signals` (`ticker, trigger_date, entry_date, entry_price, signal_type`), untuk `entry_date` **2026-08-26 s/d 2026-11-27** (rentang yang memiliki bar 15m `intraday_prices`).
- **Pembersihan artefak skala**: keluarkan sinyal yang terdampak lompatan skala dari Tahap 2 (`ENRG` trigger `2026-09-28` s/d `2026-10-07` / entry `2026-09-29` s/d `2026-10-08`, sebanyak 8 sinyal artefak HMETD) dan catat jumlah pastinya.
- **Aturan portofolio live**: maksimal **3 posisi terbuka per ticker** (strategi `GABUNGAN`). Sinyal ke-4 dst pada ticker yang sama dilewati; laporkan juga versi "semua sinyal".
- **Mesin exit**: wajib memanggil `quant/drawdown_bounce_tracker/exit_engine.py::evaluate_exit(bars_15m, entry_date, entry_price, "GABUNGAN", max_hold_days=10)` (satu sumber kebenaran dengan live; laporkan jumlah yang kena cap 10 hari).
- **Sanity check wajib**: untuk setiap sinyal yang juga ada di `trades` dengan `honest_method = 'exit_engine_v1_15m'`, return kotor ground truth harus cocok dengan `honest_pnl_percent` (**selisih ≤ 0,01 pp**). Jika tidak cocok → berhenti dan investigasi.

### A2 — Aturan stop loss di simulator harian (dikunci sebelum melihat 2021–2025)
Tiga varian stop loss harian diuji terhadap ground truth A1 pada periode kalibrasi:
- `D-low`: keluar di `min(open, SL)` bila `low <= SL`.
- `D-close`: keluar di `close` bila `close <= SL`.
- `D-mid`: keluar di `min(open, SL * 0,99)` bila `low <= SL * 0,99`.

Trailing stop harian untuk ketiga varian identik: aktif bila puncak (dari `high` hari-hari **sebelumnya**, tidak termasuk hari entry maupun `high[d]` hari yang sama) `>= entry * 1,02`; keluar di `min(open, puncak * 0,98)` bila `low <= puncak * 0,98`; urutan di dalam hari: **SL dulu, lalu TS**; time cap **10 hari bursa** (close hari ke-10).

- **Kriteria pemilihan (dikunci)**:
  - korelasi return per sinyal vs ground truth A1 **≥ 0,60**,
  - selisih rata-rata `|mean_sim - mean_gt|` **≤ 0,5 pp**,
  - kecocokan arah (untung/rugi) **≥ 70%**.
- Dari varian yang lolos ketiga syarat, pilih **korelasi tertinggi** sebagai **`E-main`**; dua varian lain dilaporkan sebagai batas atas/bawah.
- **Titik berhenti keras**: jika tidak ada satu pun varian yang lolos ketiga syarat → **BERHENTI**, tulis laporan kalibrasi saja tanpa vonis, jangan lanjut ke 2021–2025.

### A3 — Data harga
- Sumber tetap `stock_prices` `source = 'yahoo_history_incremental'`, ditambah penerapan penyesuaian dari `quant/research_r1/price_adjustments.json` (hanya di salinan cache riset, bukan di DB).
- `load_data.py` mencetak audit lompatan `|ret| >= 15%` ke laporan (tidak otomatis membuang selain yang terdaftar di `price_adjustments.json`).

### A4 — Ketentuan tetap sama dengan R1
- Ambang **H1–H6** (§2) dan klasifikasi vonis (**KUAT / LAYAK DENGAN CATATAN / TIDAK LAYAK**) tidak berubah.
- Biaya utama **0,8%** round-trip (sensitivitas `0,4%` dan `1,2%`).
- Akun **Rp18.000.000**, **3 slot × Rp6.000.000**, lot 100 lembar, cek kas harian, maks **1 posisi per ticker**, prioritas sinyal deterministik (§5.5).
- Universe **U1** (11 saham) & **U2** (universe luas di luar U1, filter likuiditas point-in-time `Rp100 miliar`; sensitivitas `Rp20 miliar`).
- Pembanding: beli-diamkan, IHSG (`data/stocks/IHSG.csv`), entry acak `200×` per trade (seed `20261201`), bootstrap `10.000` resample.
- Sensitivitas §7 hanya untuk mengukur kestabilan, **bukan** memilih parameter terbaik.


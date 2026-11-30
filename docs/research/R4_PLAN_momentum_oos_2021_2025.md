# R4 — Uji Jujur Strategi MOMENTUM 2021–2025 (Akun Rp18 jt) — Plan Eksekusi

> **Status**: PLAN — siap dieksekusi oleh sesi Claude terpisah. Ditulis 30 Nov 2026.
> **Sifat**: riset **read-only**. Tidak ada perubahan kode live, database, scheduler, atau trade.
> **Wajib baca dulu (urut)**:
> 1. `CLAUDE.md`
> 2. `reports/audit_r3_20261130.md` (kenapa GABUNGAN dihentikan & kenapa Momentum diuji)
> 3. `docs/research/R1_PLAN_gabungan_oos_2021_2025.md` + bagian **Amandemen R1-B** di akhir file
> 4. `reports/research_r1b_gabungan_oos_2021_2025.md` (metodologi yang diulang di sini)
> 5. `reports/data_check_enrg_price_scale_20261201.md` + `quant/research_r1/price_adjustments.json`
>
> **Konteks keputusan user**: Challenge modal riil Rp18 jt **DITUNDA**. GABUNGAN sudah gagal uji
> jujur (R1-B: PF 0,74, Rp18 jt → Rp2,6 jt). Momentum adalah **kandidat terakhir**: forward jujur
> +2,52% per trade setelah biaya, tapi baru 14 trade dari 2 saham (BUMI, DSSA) dalam 6 minggu.

---

## 0. Ringkasan untuk eksekutor

Pertanyaan: **"Kalau aturan MOMENTUM live dijalankan apa adanya, dengan exit yang jujur, biaya
0,8%, dan akun Rp18 jt, apakah untung di 2021–2025, dan khususnya di periode yang TIDAK dipakai
untuk memilih sahamnya?"**

Langkah:
1. Tulis & **commit amandemen R4 dulu** (§2), sebelum menjalankan apa pun.
2. Tambah aturan Momentum ke kode riset yang sudah ada (`quant/research_r1/`), reuse semua yang
   bisa (data, penyesuaian harga, portofolio, pembanding, mesin exit).
3. Sanity check kalibrasi ke sinyal Momentum forward (§5).
4. Uji utama (§6), pembanding (§7), sensitivitas (§8).
5. Laporan + entri `plan.md` + commit & push.

Aturan umum (sama seperti R1-B):
- Repo: `/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app`.
- MySQL: `nc -z 127.0.0.1 3306`; kalau mati →
  `launchctl kickstart -k gui/$(id -u)/com.luthfimirza.mariadb.autostart` (cek `pgrep -fl mysqld`
  hanya 1 instance). Client `/Applications/XAMPP/xamppfiles/bin/mysql -uroot -h127.0.0.1 sentimena_dashboard`.
  Di `intraday_prices`, kolom interval harus ditulis `` `interval` `` dan `stock_code` bisa ber-suffix `.JK`.
- `git status -sb` di awal; jangan sentuh file yang sudah dirty sebelum kamu mulai.
- Jangan `git add -A`; stage eksplisit; jangan commit `quant/research_r1/cache/`.
- Jangan kirim Telegram; jangan jalankan command terjadwal.

---

## 1. Kenapa periode harus dipisah (PENTING)

Komentar di `quant/drawdown_bounce_tracker/detect_signal.py` (baris ~135–147, "Fase BL") menyatakan:
- Momentum divalidasi di **6 saham**, hanya **BUMI/DEWA/BRPT** yang lulus penuh (DSSA ditambah
  belakangan, Fase CH). ESSA sebagian, SMGR/UNVR gagal.
- **"validasi ini SELURUHNYA terjadi di dalam rezim tren-naik yang sama (2024-sekarang)"** dan
  **"belum teruji di kondisi pasar sideways/turun panjang"**.

Artinya pemilihan saham (dan ambang RSI 60) **sudah melihat data 2024–2026**. Jadi:
- **Periode OOS murni = 2021-09-02 s/d 2023-12-29.** Ini satu-satunya bagian 2021–2025 yang tidak
  dipakai untuk memilih aturan/saham.
- **2024-01-02 s/d 2025-11-28 = periode seleksi** (in-sample). Tetap dilaporkan, tapi tidak boleh
  dipakai sebagai bukti utama.
- Universe luas (U2) tidak dipilih berdasarkan hasil Momentum, jadi lebih jujur di seluruh periode.

---

## 2. Amandemen R4 (tulis di akhir file ini sebagai bagian "Amandemen terkunci", commit DULU)

Sebelum menjalankan apa pun, tambahkan di **akhir file plan ini** bagian
`## Amandemen terkunci R4 (tanggal)` yang menyalin ulang secara ringkas §3 (aturan), §4 (universe
& periode), §5.3 (kriteria sanity), dan §9 (hipotesis & ambang), plus perubahan apa pun yang kamu
perlukan setelah membaca kode, dengan alasannya. **Commit** dengan pesan
`docs(r4): lock momentum OOS amendment before running`. Hash commit ini harus lebih awal dari
commit hasil.

---

## 3. Aturan MOMENTUM yang dibekukan (salin dari kode live, jangan "diperbaiki")

Sumber kebenaran: `detect_signal.py` (`MOMENTUM_RSI_THRESHOLD`, `MOMENTUM_TICKERS`,
`detect_momentum()` baris ~816–846, `rsi()` baris ~618–623) dan
`quant/drawdown_bounce_tracker/exit_engine.py::evaluate_exit`. Baca dulu; kalau ada beda dengan
spesifikasi di bawah, **kode yang menang**, catat bedanya di amandemen.

### 3.1 Indikator
- RSI14 gaya Wilder persis seperti `rsi()` live: `delta = close.diff()`;
  `gain = delta.clip(lower=0).ewm(alpha=1/14, adjust=False).mean()`; `loss` analog;
  `RSI = 100 − 100/(1 + gain/loss)`. Pakai **Close mentah** (setelah `price_adjustments.json`).
- **Warm-up 150 hari bursa** per ticker sebelum sinyal boleh dihitung (RSI EWM butuh ~150 hari
  supaya stabil, lihat komentar Fase BX di `detect_signal.py` ~baris 636–645).
  - Untuk BUMI, DEWA, BRPT tersedia histori panjang di `data/stocks/{TICKER}.csv` (sejak 2001-an).
    **Boleh** dipakai **hanya untuk warm-up RSI** sebelum 2021-09-02, setelah dicek skalanya cocok
    dengan `stock_prices` di tumpang-tindih tanggal (selisih close ≤ 1% di ≥ 95% hari). Kalau tidak
    cocok, warm-up dari `stock_prices` saja (sinyal baru mulai ~April 2022). Catat pilihannya.
  - DSSA & ticker U2: warm-up dari `stock_prices` saja.

### 3.2 Trigger & entry
- Sinyal di hari t kalau `RSI14[t] > 60`.
- Entry = **Close hari bursa t+1**.
- Sinyal muncul **setiap hari** selama RSI > 60. Itu perilaku asli; penanganannya lewat aturan
  portofolio (§3.4), bukan dengan mengubah trigger.

### 3.3 Exit
- **E-main** = aturan harian **D-close** yang sudah dikalibrasi di R1-B (mesin exit yang sama:
  strategi `MOMENTUM` memakai konstanta default `exit_engine`: SL −3,5% close, TS aktif setelah
  puncak ≥ +2%, pullback 2%). Implementasi harian persis seperti `rules.py` R1-B untuk D-close:
  - SL: keluar di `close` bila `close ≤ entry × 0,965`.
  - TS: aktif bila puncak (dari `high` hari-hari **sebelumnya**) ≥ entry × 1,02; keluar di
    `min(open, puncak × 0,98)` bila `low ≤ puncak × 0,98`.
  - Urutan dalam hari: SL dulu, lalu TS. Cap 10 hari bursa (close hari ke-10).
- **D-low** dan **D-mid** dilaporkan sebagai batas bawah/atas (definisi sama dengan Amandemen R1-B).

### 3.4 Akun Rp18 jt
Sama dengan R1-B §A4 / R1 §5.5: modal Rp18.000.000, maks **3 posisi**, target Rp6.000.000 per
posisi, lot 100 lembar, cek kas, **maks 1 posisi per ticker**. Prioritas kalau sinyal lebih banyak
dari slot kosong: **RSI14 tertinggi dulu**, lalu kode ticker alfabetis (deterministik; dikunci di
amandemen). Biaya utama 0,8% round-trip (0,4% beli + 0,4% jual).

Laporkan juga versi **"paper live"** (meniru live: Rp10 jt per sinyal, maks 3 posisi per ticker,
tanpa batas kas) supaya bisa dibandingkan dengan data forward.

---

## 4. Universe & periode

| Universe | Isi | Catatan |
|---|---|---|
| **U1** | `BUMI, DEWA, BRPT, DSSA` (= `MOMENTUM_TICKERS`) | Dipilih dari data 2024+, bias seleksi di 2024–2025 |
| **U1-ext** | `ESSA, SMGR, UNVR` | Saham yang dulu **ditolak** di Fase BL. Info saja: kalau strateginya benar, mestinya tidak jauh lebih buruk di sini |
| **U2** | Semua ticker `stock_prices` lain (selain U1 & U1-ext), filter likuiditas point-in-time rata-rata nilai transaksi 20 hari ≥ **Rp100 miliar** (sensitivitas Rp20 miliar) | Kontrol bias seleksi |

| Periode | Tanggal sinyal | Peran |
|---|---|---|
| **P-OOS** | 2021-09-02 s/d 2023-12-29 | **Bukti utama** untuk U1 |
| **P-SEL** | 2024-01-02 s/d 2025-11-28 | Periode seleksi, dilaporkan sebagai info |
| **P-ALL** | 2021-09-02 s/d 2025-11-28 | Gabungan, untuk H1–H6 & perbandingan dengan R1-B |

Data: `stock_prices` source `yahoo_history_incremental` + `price_adjustments.json` (11 aturan,
termasuk BNBR/MINA/COCO di 2021–2025). Tambahkan pengecekan lompatan |ret| ≥ 15% seperti R1-B A3
dan cetak di laporan.

---

## 5. Sanity check ke data forward (bukan gerbang kalibrasi penuh)

Mesin exit Momentum identik dengan GABUNGAN, dan aturan D-close sudah dikalibrasi di R1-B. Jadi di
R4 cukup **sanity check** (n kecil), bukan kalibrasi ulang.

### 5.1 Ground truth
- Sinyal: `quant/drawdown_bounce_tracker/tracker.sqlite3` tabel `momentum_signals`
  (34 sinyal, entry 2026-08-13 s/d 2026-10-07), hanya yang entry ≥ 2026-08-26 (ada bar 15m).
- Replay: `exit_engine.evaluate_exit(bars_15m, entry_date, entry_price, "MOMENTUM", max_hold_days=10)`.
- Cek silang: untuk sinyal yang juga ada di `trades` (`strategy_label='momentum'`,
  `honest_method='exit_engine_v1_15m'`), return harus sama dengan `honest_pnl_percent`
  (selisih ≤ 0,01 pp). Kalau tidak sama → berhenti, cari tahu kenapa.

### 5.2 Bandingkan dengan simulator harian (D-close, tanpa biaya, tanpa aturan akun)
Laporkan n, korelasi, selisih rata-rata, kecocokan arah, dan tabel semua sinyal.

### 5.3 Kriteria (dikunci)
- **Berhenti** kalau selisih rata-rata |sim − 15m| > **1,0 pp** **atau** kecocokan arah < **60%**.
  Laporkan penyebabnya, jangan lanjut.
- Kalau n < 15, tetap lanjut, tapi beri label "sanity check lemah (n kecil)".

---

## 6. Uji utama

Untuk setiap universe (U1, U1-ext, U2) × periode (P-OOS, P-SEL, P-ALL):
1. Daftar sinyal mentah (jumlah per ticker per tahun).
2. Statistik per trade (posisi independen, biaya 0,8%).
3. Simulasi akun Rp18 jt → kurva ekuitas harian. **Untuk P-OOS, akun dimulai ulang Rp18 jt di
   awal P-OOS; untuk P-SEL, dimulai ulang Rp18 jt di awal P-SEL** (supaya tiap periode dinilai
   sendiri).
4. Episode independen (sinyal ticker yang sama dengan jeda < 15 hari kalender = 1 episode).
5. Versi "paper live" (§3.4).

Metrik wajib (sama dengan R1 §6.4): n, WR, rata-rata & median per trade (kotor & net), PF,
expectancy Rp, return akun, CAGR, max drawdown (Rp & %), Calmar, Sharpe harian, runtun kalah
terpanjang, hari terlama di bawah puncak, distribusi hasil exit, sinyal dilewati per alasan,
breakdown per tahun / per ticker / per kluster (`CLUSTERS` dari
`research_ff1_sizing_breadth_cluster.py`), konsentrasi profit (3 ticker & 5 trade teratas).

---

## 7. Pembanding

- **Beli-diamkan** saham yang sama, jendela entry–exit yang sama, biaya sama.
- **IHSG** per periode (P-OOS, P-SEL, P-ALL) dan per tahun. Sumber `data/stocks/IHSG.csv`
  (sampai 2026-07-31; cukup).
- **Entry acak**: untuk tiap trade terambil, 200 tanggal entry acak di ticker yang sama dalam tahun
  yang sama, exit & biaya sama, seed `20261201`, bootstrap CI95 selisih rata-rata (10.000 resample).
- **Pembanding regime (info, BUKAN filter yang boleh dipilih):** hasil per trade dipisah menurut
  kondisi IHSG di hari trigger: `IHSG close > MA20` vs `≤ MA20`. Hanya dilaporkan. Kalau terlihat
  menarik, itu kandidat riset berikutnya dengan data lain, **bukan** aturan baru di R4.

---

## 8. Sensitivitas (kestabilan, dilarang dipakai memilih parameter)

U1, P-ALL, E-main, akun Rp18 jt; satu dimensi diubah, sisanya default:

| Dimensi | Nilai |
|---|---|
| Biaya | 0,4% / **0,8%** / 1,2% |
| Ambang RSI | 55 / **60** / 65 |
| Stop loss | −3,0% / **−3,5%** / −4,0% |
| Pullback trailing | 1,5% / **2,0%** / 2,5% |
| Aktivasi trailing | +1% / **+2%** / +3% |
| Slot | 2×Rp9 jt / **3×Rp6 jt** / 4×Rp4,5 jt |

"Stabil" kalau PF ≥ 1,2 di **semua** sel. Kalau hanya bagus di nilai default → "rapuh".

---

## 9. Hipotesis & ambang (DIKUNCI)

Semua setelah biaya 0,8%, E-main, akun Rp18 jt.

| ID | Hipotesis | Lulus jika |
|---|---|---|
| **H1** | Untung di U1, P-ALL | PF ≥ **1,5** DAN return > 0 |
| **H2** | Tidak bergantung satu tahun | Tidak ada tahun kalender 2022–2025 dengan return akun < **−10%**; minimal **3 dari 4** tahun positif |
| **H3** | Trigger lebih baik dari entry acak (U1, P-ALL) | Selisih ≥ **+0,5 pp** DAN CI95 bawah > 0 |
| **H4** | Mengalahkan pasif (U1, P-ALL) | Return akun > IHSG DAN rata-rata/trade > beli-diamkan |
| **H5** | Tidak bergantung pemilihan saham | U2, P-ALL: PF ≥ **1,3** DAN return > 0 |
| **H6** | Risiko wajar | Max drawdown akun U1 P-ALL ≤ **25%** |
| **H7** | **Lolos di data yang tidak dipakai memilih saham** | U1, **P-OOS**: PF ≥ **1,3** DAN return > 0 DAN n ≥ 30 |

**Vonis (pilih satu):**
- **KUAT** — H1–H7 semua lulus.
- **LAYAK DENGAN CATATAN** — H1, H6, **H7** lulus, tapi salah satu dari H2/H3/H4/H5 gagal. Boleh
  dipertimbangkan untuk challenge kecil dengan catatan risiko eksplisit.
- **TIDAK LAYAK** — H7 gagal, atau H1 gagal, atau H6 gagal.

Kalau total trade U1 P-ALL < 40 → label **"BELUM CUKUP DATA"**, vonis maksimal "LAYAK DENGAN CATATAN".

---

## 10. Implementasi (reuse kode R1-B)

- `quant/research_r1/rules.py`: tambah fungsi `rsi14_wilder()` (identik dengan live) dan
  `momentum_signals(df, threshold=60)`; jangan ubah fungsi GABUNGAN.
- `quant/research_r1/run_r4.py` (baru): orkestrasi §5–§8, output ke `output/research_r4/`
  (`r4_summary.json`, `r4_trades_{universe}_{periode}.csv`, `r4_sanity_15m.csv`, grafik PNG).
- Pakai ulang `load_data.py` (dengan `price_adjustments.json`), `portfolio.py`,
  `benchmarks.py`. Kalau perlu parameter baru (prioritas RSI tertinggi), tambahkan sebagai
  argumen opsional dengan default perilaku lama, supaya hasil R1-B tetap bisa direproduksi.
- Test baru di `quant/research_r1/test_rules.py` (atau `test_momentum.py`):
  1. RSI identik dengan `detect_signal.rsi()` pada seri contoh (selisih < 1e-9);
  2. trigger RSI > 60 (bukan ≥), entry t+1;
  3. warm-up 150 hari dihormati;
  4. prioritas slot RSI tertinggi;
  5. reproduksi R1-B tidak berubah (jalankan ringkas satu fungsi R1-B dan bandingkan angka utama
     dengan `output/research_r1/r1b_summary.json`).
  `python3 -m pytest quant/research_r1/ -q` harus hijau.

---

## 11. Laporan

`reports/research_r4_momentum_oos_2021_2025.md`, urutan:
1. **Vonis** + tabel H1–H7 (angka & lulus/gagal).
2. **Ringkasan awam 5 kalimat**: Rp18 jt jadi berapa di P-OOS dan P-ALL, drawdown terburuk (Rp),
   tahun terburuk, dibanding IHSG, dan apa artinya untuk challenge.
3. Sanity check 15m (§5).
4. Tabel utama U1 / U1-ext / U2 × P-OOS / P-SEL / P-ALL.
5. Pembanding (termasuk pemisahan regime IHSG, sebagai info).
6. Sensitivitas.
7. Perbandingan singkat dengan GABUNGAN (R1-B) pada tabel yang sama.
8. Keterbatasan (wajib): bias seleksi U1 di P-SEL, bar harian vs 15m, sinyal beruntun tiap hari,
   survivorship U2, warm-up RSI, penyesuaian harga.
9. Implikasi untuk challenge Rp18 jt.
10. Cara reproduksi.

Entri `plan.md` ("Fase R4 — Uji Momentum 2021–2025"), 10–15 baris; hasil gagal tetap dicatat.
Commit hasil: `research(r4): momentum honest OOS 2021-2025 (Rp18 jt account)`.

---

## 12. Larangan

- ❌ Jangan ubah ambang H1–H7, aturan trigger, konstanta exit, universe, periode, atau prioritas
  slot setelah melihat hasil. Perubahan terpaksa = amandemen bertanggal baru + jalankan ulang
  **semua** varian.
- ❌ Jangan memilih parameter terbaik dari sensitivitas; jangan menambah filter (termasuk filter
  regime IHSG) ke aturan utama.
- ❌ Jangan pakai `pnl_percent` lama, baris `SIMULASI`, atau Grade A+/A/B/C sebagai input.
- ❌ Jangan ubah kode live, DB, `trades`, atau setting apa pun.

---

## Hasil yang dikirim balik ke sesi utama (tempel ini)

1. Hash commit amandemen (harus lebih awal) + hash commit hasil + path laporan.
2. Sanity check 15m: n, korelasi, selisih rata-rata, kecocokan arah, lanjut/berhenti.
3. **Vonis** + tabel H1–H7 + ringkasan awam 5 kalimat.

## Amandemen terkunci R4 (30 November 2026)

> Dibekukan dan di-commit sebelum ekspor ulang, sanity check, atau uji OOS R4. Tidak mengubah
> kode live, database MySQL, scheduler, Telegram, hasil R1-B, aturan MOMENTUM, universe, periode,
> atau ambang keputusan.

### Aturan dan prioritas eksekusi
- Trigger MOMENTUM adalah `RSI14 > 60` dengan Wilder EWM (`alpha=1/14`, `adjust=False`) pada
  Close setelah `price_adjustments.json`; entry pada Close hari bursa berikutnya. Sinyal harian
  berulang selama RSI berada di atas 60 tetap dipertahankan.
- Warm-up RSI menggunakan 150 hari bursa. BUMI, DEWA, dan BRPT boleh memakai CSV historis hanya
  bila audit overlap terhadap `stock_prices` memenuhi selisih Close <= 1% pada minimal 95% hari;
  DSSA dan U2 hanya memakai `stock_prices`.
- Exit harian utama adalah `D-close`: SL ketika `close <= entry * 0.965`, lalu trailing stop
  setelah puncak hari sebelumnya >= `entry * 1.02` dengan pullback 2%, dan time cap 10 hari
  bursa. `D-low` dan `D-mid` hanya batas sensitivitas. Biaya utama 0,8% round-trip.
- Akun memakai Rp18.000.000, tiga slot Rp6.000.000, lot 100, tanpa margin, maksimum satu posisi
  per ticker. Jika slot bersaing, urutkan RSI14 menurun lalu ticker menaik. Varian paper-live
  memakai Rp10.000.000 per sinyal, maksimum tiga posisi per ticker, tanpa batas kas.

### Universe, periode, dan evaluasi
- U1: BUMI, DEWA, BRPT, DSSA. U1-ext: ESSA, SMGR, UNVR. U2: ticker lain di luar dua set tersebut
  dengan likuiditas point-in-time rata-rata nilai transaksi 20 hari >= Rp100 miliar; Rp20 miliar
  hanya sensitivitas.
- P-OOS (`2021-09-02` s/d `2023-12-29`) adalah bukti utama. P-SEL (`2024-01-02` s/d
  `2025-11-28`) hanya informasi. P-ALL (`2021-09-02` s/d `2025-11-28`) dipakai untuk H1-H6.
- Sanity check memakai sinyal `momentum_signals` entry >= `2026-08-26` dan replay
  `exit_engine.evaluate_exit`. Korelasi dilaporkan; sesuai §5.3, riset berhenti hanya bila
  selisih rata-rata > 1,00 pp atau kecocokan arah < 60%. Mismatch replay terhadap
  `honest_pnl_percent` > 0,01 pp menghentikan riset.
- H1-H7, klasifikasi vonis, pembanding IHSG/beli-diamkan/entry acak, serta laporan regime
  `IHSG > MA20` tetap persis seperti §7-§9. Regime tidak boleh dipromosikan menjadi filter.

### Implementasi riset
- Tambahkan runner R4 terpisah di `quant/research_r1/` dan output khusus `output/research_r4/`;
  reuse loader, penyesuaian harga, portofolio, pembanding, dan simulasi exit R1-B tanpa mengubah
  file hasil R1-B. Cache R1 yang sudah ada boleh dibaca, tetapi tidak di-stage.
- Alasan: runner terpisah menjaga artefak R1-B tetap tidak berubah dan mencegah aturan Momentum
  bercampur dengan aturan GABUNGAN.
4. Tabel ringkas: U1 P-OOS, U1 P-SEL, U1 P-ALL, U2 P-ALL (n, PF, rata-rata net/trade, return akun,
   max DD), plus IHSG di periode yang sama.
5. Hasil `pytest` dan konfirmasi angka R1-B tidak berubah.

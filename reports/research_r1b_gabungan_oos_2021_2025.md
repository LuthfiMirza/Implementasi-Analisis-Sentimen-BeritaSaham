# Riset R1-B — Uji Out-of-Sample GABUNGAN (2021–2025, Akun Rp18 Juta) dengan Kalibrasi 15-Menit Jujur

> **Tanggal eksekusi:** 30 November 2026  
> **Dasar metodologi:** [`docs/research/R1_PLAN_gabungan_oos_2021_2025.md`](../docs/research/R1_PLAN_gabungan_oos_2021_2025.md) (termasuk **Amandemen R1-B A1–A4** yang dikunci dan di-commit di `99d4e41` *sebelum* menjalankan kalibrasi maupun uji OOS) dan [`docs/research/R3_PLAN_ui_enrg_r1b.md`](../docs/research/R3_PLAN_ui_enrg_r1b.md) §3.  
> **Laporan terkait:** R1 awal (berhenti di kalibrasi): [`reports/research_r1_gabungan_oos_2021_2025.md`](research_r1_gabungan_oos_2021_2025.md) | Audit P&L forward: [`reports/audit_r1_dan_pnl_forward_20261130.md`](audit_r1_dan_pnl_forward_20261130.md) | Cek skala ENRG & 130 ticker: [`reports/data_check_enrg_price_scale_20261201.md`](data_check_enrg_price_scale_20261201.md).  
> **Sifat eksekusi:** Read-only terhadap kode live, MySQL, scheduler, dan Telegram.

---

## 1. Vonis & Tabel Hipotesis H1–H6

### **VONIS AKHIR: `TIDAK LAYAK` — Challenge Modal Riil Rp18 Juta DITUNDA**

Seluruh hipotesis terkunci (**H1 hingga H6**, **0/6 lulus**) gagal pada periode uji utama **2021-09-02 s/d 2025-11-28** dengan aturan SL harian terpilih **`D-close`** (`E-main`), akun **Rp18.000.000** (`3 slot × Rp6.000.000`), biaya **0,8% round-trip**, dan data harga yang sudah disesuaikan memakai `quant/research_r1/price_adjustments.json`. Jumlah sampel U1 (`611` trade) jauh melampaui syarat minimum (`40` trade).

| ID | Hipotesis (Terkunci di R1 §2) | Ambang Lulus | Hasil R1-B (`E-main` = `D-close`) | Status |
|---|---|---|---|---|
| **H1** | GABUNGAN profit setelah biaya di U1 (11 saham) | PF ≥ `1,50` DAN Total Return > `0%` | PF = **`0,74`**, Total Return = **`−85,55%`** (Rp18,00 jt → Rp2,60 jt) | **GAGAL** |
| **H2** | Tidak bergantung pada satu tahun bagus | Tidak ada tahun penuh (2022–2025) < `−10%` DAN minimal `3/4` tahun > `0%` | 2022: **`−10,03%`**, 2023: **`−44,83%`**, 2024: **`−30,67%`**, 2025: **`−51,26%`** (**`0/4`** positif; min **`−51,26%`**) | **GAGAL** |
| **H3** | Trigger punya nilai tambah dibanding entry acak | Selisih rata-rata GABUNGAN − acak ≥ `+0,50 pp` DAN bootstrap CI95 bawah > `0` | GABUNGAN **`−0,440%`** vs Acak **`−0,236%`** → selisih **`−0,204 pp`**, CI95 **`[−0,673, +0,287] pp`** (`p = 0,790`) | **GAGAL** |
| **H4** | Mengalahkan investasi pasif | Return akun > IHSG DAN avg/trade > beli-diamkan jendela sama | Akun **`−85,55%`** vs IHSG **`+39,99%`**; avg/trade **`−0,440%`** vs beli-diamkan jendela sama **`−0,425%`** | **GAGAL** |
| **H5** | Tidak bergantung pada pemilihan saham (U2) | U2 (Rp100 M) PF ≥ `1,30` DAN Total Return > `0%` | U2 (`n = 640`): PF = **`0,85`**, Total Return = **`−54,00%`** (Rp18,00 jt → Rp8,28 jt) | **GAGAL** |
| **H6** | Risiko wajar untuk akun kecil | Max Drawdown akun ≤ `25%` | Max DD = **`−89,34%`** (**`−Rp16.410.302`**); runtun kalah terpanjang **`17`** kali | **GAGAL** |

---

## 2. Ringkasan Awam (5 Kalimat)

1. Jika aturan GABUNGAN dijalankan apa adanya dari September 2021 sampai November 2025 dengan biaya riil 0,8% per beli-jual, modal **Rp18.000.000** menyusut menjadi **Rp2.600.591** (**−85,55%**) di 11 saham utama (U1) dan **Rp8.279.417** (**−54,00%**) di 119 saham luas (U2).
2. Penurunan terdalam dari puncak (*max drawdown*) pada akun U1 mencapai **−Rp16.410.302** (**−89,34%**), dengan rentetan kalah terpanjang **17 transaksi berturut-turut** dan akun berada di bawah puncak selama **1.541 hari kalender**.
3. Tahun terburuknya adalah **2025** dengan kerugian akun **−51,26%**, dan tidak ada satu pun dari empat tahun penuh (2022–2025) yang ditutup untung (2022 −10,03%, 2023 −44,83%, 2024 −30,67%, 2025 −51,26%).
4. Pada periode yang persis sama, indeks **IHSG naik +39,99%** (dari 6.078 ke 8.509, sehingga Rp18 jt akan menjadi sekitar Rp25,20 jt), dan rata-rata hasil per transaksi GABUNGAN (−0,44%) bahkan lebih rendah daripada masuk pada tanggal acak (−0,24%).
5. Artinya untuk challenge modal riil Rp18 juta: **challenge wajib ditunda** dan aturan GABUNGAN versi saat ini **tidak boleh dipakai dengan uang sungguhan**, karena baik di data forward 15-menit jujur (Agu–Nov 2026: −0,74% net) maupun di uji historis 2021–2025 hasilnya konsisten merugi setelah biaya.

---

## 3. Kalibrasi R1-B (Amandemen A1 & A2)

### 3.1 Ground Truth A1 (`exit_engine.evaluate_exit` pada Bar 15-Menit)
- **Sumber sinyal:** `quant/drawdown_bounce_tracker/tracker.sqlite3` tabel `signals`, `entry_date` **`2026-08-26` s/d `2026-11-27`** (`278` sinyal mentah).
- **Pembersihan artefak skala (Tahap 2):** dikeluarkan tepat **`8` sinyal artefak HMETD `ENRG`** (`trigger_date` `2026-09-28` s/d `2026-10-07`, `entry_date` `2026-09-29` s/d `2026-10-08`), menyisakan **`270` sinyal bersih**.
- **Sanity check wajib A1 terhadap `trades.honest_pnl_percent` (`honest_method = 'exit_engine_v1_15m'`):**
  - Replay langsung menggunakan `trades.entry_price` pada **`207` trade**: **LULUS**, selisih maksimum = **`0,0000 pp`** (`≤ 0,01 pp`).
  - Cocok silang menggunakan `signals.entry_price` pada **`201` trade** dengan `entry_price` identik: **LULUS**, selisih maksimum = **`0,0000 pp`** (`≤ 0,01 pp`). Tercatat 5 trade (`#748 PTRO`, `#755 BUMI`, `#856 BUMI`, `#857 DEWA`, `#880 ENRG`) yang punya harga entry 15:45 live sedikit berbeda dari `signals.entry_price`, dan 1 trade (`#742 ENRG` 8 Okt) masuk daftar 8 artefak HMETD yang dikeluarkan.
- **Aturan maks 3 posisi terbuka/ticker (`cap3`) vs semua sinyal:**
  - Di ground truth 15-menit jujur (`n = 270`), rata-rata return kotor = **`−0,546%`** (median `−0,873%`, WR `41,5%`), distribusi exit = **`165` `trailing_stop`** (`61,1%`), **`105` `stop_loss`** (`38,9%`), **`0` `time_target`** (0 kena cap 10 hari), **`0` `end_of_window`**.
  - Karena **`238/270` (`88,1%`)** sinyal keluar di hari bursa pertama (`T+1`) — terdiri dari **`142` (`52,6%`) `trailing_stop` hari ke-1** dan **`96` (`35,6%`) `stop_loss` hari ke-1** — jumlah maksimum posisi aktif bersamaan per ticker hanya **2**, sehingga `cap3` menerima **`270/270`** sinyal (`0` dilewati; set `cap3` identik dengan set "semua sinyal").

### 3.2 Pemilihan Aturan Stop Loss Harian (A2)
Setiap varian harian dijalankan memakai `rules.simulate_exit(..., mode="E-main", target_hold_days=10, max_exit_date="2026-11-30")` dengan `entry_price` yang disetarakan terhadap sinyal (`signals.entry_price` disesuaikan lewat `price_adjustments.json` untuk skala harian yang seragam) agar perbandingan murni mengukur akurasi aturan exit harian terhadap bar 15-menit.

**Kriteria terkunci A2:** `corr ≥ 0,60` DAN `|mean_sim − mean_gt| ≤ 0,50 pp` DAN `sign_match ≥ 70,0%`.

| Varian SL Harian | `n` | Korelasi (`≥ 0,60`) | Mean Sim | Mean GT | Selisih Mean (`|.| ≤ 0,50 pp`) | Cocok Arah (`≥ 70%`) | MAE (pp) | Distribusi Exit Sim | Status A2 |
|---|---:|---:|---:|---:|---:|---:|---:|---|---|
| `D-low` (`low ≤ SL`) | 270 | `0,6884` | `−1,092%` | `−0,546%` | `−0,546 pp` ❌ | `77,78%` | `2,65` | SL `178`, TS `87`, EOD `5` | **GAGAL** (terlalu ketat) |
| **`D-close` (`close ≤ SL`)** | **270** | **`0,6171`** ✅ | **`−0,806%`** | **`−0,546%`** | **`−0,260 pp`** ✅ | **`74,07%`** ✅ | **`3,66`** | **TS `139`, SL `126`, EOD `5`** | **LULUS — DIPILIH (`E-main`)** |
| `D-mid` (`low ≤ SL×0,99`) | 270 | `0,6935` | `−1,232%` | `−0,546%` | `−0,686 pp` ❌ | `78,89%` | `2,73` | SL `165`, TS `100`, EOD `5` | **GAGAL** (SL terlalu dalam) |

- **Pilihan terkunci:** **`D-close`** menjadi satu-satunya varian yang lolos ketiga syarat A2 dan dikunci sebagai **`E-main`**. `D-low` dan `D-mid` tetap dilaporkan berdampingan sebagai batas sensitivitas exit harian pada §4.
- **Catatan transparansi sensitivitas harga entry (15:45 vs 16:00):** Apabila simulator harian memakai `stock_prices.close` (penutupan 16:00) sementara ground truth memakai `signals.entry_price` (yang pada 57 sinyal direkam saat *pre-closing* 15:45, mis. `RAJA 2026-11-10`: Rp438 vs Rp466), maka korelasi `D-close` turun tipis ke `0,5964` (`mean_diff = −0,393 pp`, `sign = 73,33%`). Margin kelulusan `D-close` (`0,6171` vs `0,6000`) tergolong sempit karena 52,6% exit 15m terjadi lewat *trailing stop* intraday pada hari `T+1` yang secara struktural tidak dapat ditangkap oleh bar harian (lihat `output/research_r1/calibration_r1b_top20_diffs.csv`).

---

## 4. Hasil Uji Utama 2021–2025 (U1 & U2)

Periode sinyal: **`2021-09-02` s/d `2025-11-28`** (posisi terbuka akhir November ditutup memakai data hingga Desember 2025). Akun **Rp18.000.000**, `3 slot × Rp6.000.000`, lot 100 lembar, maks 1 posisi/ticker, biaya **0,8% round-trip**.

### 4.1 Ringkasan Sinyal Mentah (Sebelum Aturan Portofolio, Biaya 0,8%)

| Universe | Sinyal Mentah | Ticker Aktif | Tipe Sinyal (`ret2d` / `drawdown` / `ganda`) | WR (%) | Avg Net (%) | Median Net (%) | PF | Avg Hold | Episode Independen (WR / Avg) |
|---|---:|---:|---|---:|---:|---:|---:|---:|---|
| **U1 (11 saham)** | 1.419 | 11 | `803` / `399` / `217` | 47,4% | −0,565% | −0,255% | 0,78 | 2,41 hr | 301 ep (`47,5%` / `+0,365%`) |
| **U2 (`≥ Rp100 M`)** | 1.877 | 47 | `873` / `648` / `356` | 46,1% | −0,616% | −0,416% | 0,76 | 2,66 hr | 386 ep (`42,5%` / `−0,057%`) |
| U2 (`≥ Rp20 M`, sens.) | 4.417 | 82 | `2.132` / `1.491` / `794` | 45,8% | −0,546% | −0,329% | 0,78 | 2,65 hr | 956 ep (`45,3%` / `+0,092%`) |

### 4.2 Metrik Akun Rp18 Juta — Utama (`E-main = D-close`) & Varian Batas

| Universe & Varian | Trade | WR | Avg Net | Med Net | PF | Expectancy/Trade | Ekuitas Akhir | Total Return | CAGR | Max DD (%) | Max DD (Rp) | Sharpe | Streak Kalah | Avg Hold |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| **U1 — `E-main (D-close)`** | **611** | **48,8%** | **−0,44%** | **−0,05%** | **0,74** | **−Rp25.204** | **Rp2.600.591** | **−85,55%** | **−36,06%** | **−89,34%** | **−Rp16.410.302** | **−0,88** | **17** | **2,35 hr** |
| U1 — `D-low` (batas bawah SL) | 618 | 42,6% | −0,41% | −0,80% | 0,65 | −Rp24.985 | Rp2.559.477 | −85,78% | −36,30% | −88,76% | −Rp16.365.430 | −0,89 | 12 | 2,13 hr |
| U1 — `D-mid` (batas SL) | 584 | 44,9% | −0,51% | −0,56% | 0,66 | −Rp25.595 | Rp3.052.598 | −83,04% | −33,62% | −89,74% | −Rp16.484.228 | −0,80 | 12 | 2,25 hr |
| U1 — `E-notime` (`D-close`) | 619 | 47,3% | −0,51% | −0,22% | 0,73 | −Rp25.123 | Rp2.449.046 | −86,39% | −36,96% | −89,64% | −Rp16.465.171 | −0,90 | 17 | 2,36 hr |
| U1 — `E-optimistic` (`D-close`) | 581 | 23,1% | −1,75% | −0,80% | 0,13 | −Rp30.952 | Rp16.871 | −99,91% | −80,29% | −99,92% | −Rp18.015.469 | −3,59 | 38 | 1,68 hr |
| U1 — Compounding (info) | 706 | 47,9% | −0,55% | −0,18% | 0,72 | −Rp19.579 | Rp4.177.362 | −76,79% | −28,67% | −84,50% | −Rp15.524.093 | −0,83 | 17 | 2,37 hr |
| U1 — Cluster Cap = 1 (info) | 603 | 47,6% | −0,62% | −0,19% | 0,75 | −Rp24.384 | Rp3.296.605 | −81,69% | −32,42% | −85,71% | −Rp15.650.249 | −0,78 | 15 | 2,35 hr |
| **U2 (`Rp100 M`) — `E-main (D-close)`** | **640** | **46,1%** | **−0,34%** | **−0,40%** | **0,85** | **−Rp15.188** | **Rp8.279.417** | **−54,00%** | **−16,43%** | **−73,42%** | **−Rp15.602.538** | **−0,18** | **9** | **2,60 hr** |
| U2 (`Rp100 M`) — `D-low` | 615 | 38,0% | −0,63% | −4,30% | 0,63 | −Rp27.016 | Rp1.385.174 | −92,30% | −44,75% | −95,06% | −Rp19.653.835 | −0,95 | 14 | 2,29 hr |
| U2 (`Rp100 M`) — `D-mid` | 557 | 41,8% | −0,62% | −0,80% | 0,61 | −Rp30.725 | Rp886.379 | −95,08% | −50,18% | −96,39% | −Rp19.915.729 | −1,03 | 12 | 2,52 hr |
| U2 (`Rp20 M`, sens.) — `D-close` | 842 | 43,7% | −0,58% | −0,49% | 0,63 | −Rp20.417 | Rp808.997 | −95,51% | −51,21% | −96,63% | −Rp17.770.661 | −1,08 | 14 | 2,51 hr |
| U2 (`Rp100 M`) — Cluster Cap = 1 | 591 | 45,9% | −0,42% | −0,47% | 0,83 | −Rp18.344 | Rp7.158.736 | −60,23% | −19,29% | −79,51% | −Rp16.897.813 | −0,27 | 12 | 2,61 hr |
| U1+U2 (`Rp100 M`, info) — `D-close` | 816 | 48,9% | −0,29% | −0,10% | 0,81 | −Rp16.426 | Rp4.596.730 | −74,46% | −27,13% | −82,39% | −Rp14.950.256 | −0,55 | 14 | 2,33 hr |

- **Metrik tambahan U1 `E-main`:** Calmar = **`−0,40`**, *Max Underwater* = **`1.541` hari**, distribusi exit = `trailing_stop: 417 (68,2%)`, `stop_loss: 191 (31,3%)`, `time_target: 3 (0,5%)`; episode independen = **`271` episode** (WR `46,1%`, avg `+0,25%`, median `−0,18%`). Konsentrasi: 3 ticker teratas (`RAJA`, `PTRO`, `DEWA`) menghasilkan akumulasi **`−Rp617.499`** (hanya 1 ticker positif, `RAJA +Rp320.336`); 5 trade terbaik menyumbang `+Rp5.754.998` tetapi tidak cukup menutup akumulasi rugi.
- **Metrik tambahan U2 `E-main`:** Calmar = **`−0,22`**, *Max Underwater* = **`1.352` hari**, distribusi exit = `trailing_stop: 408 (63,8%)`, `stop_loss: 226 (35,3%)`, `time_target: 6 (0,9%)`; episode independen = **`280` episode** (WR `46,1%`, avg `+0,11%`, median `−0,34%`).
- **Catatan `E-optimistic` (`PF 0,13`):** Karena urutan intraday dibalik (`peak` diperbarui dari `high[d]` sebelum cek `low[d] ≤ peak × 0,98`), banyak posisi pada hari volatil langsung terkena *trailing stop* di hari `T+1` dekat titik impas lalu tergerus biaya 0,8% — mencerminkan risiko *whipsaw* intraday yang juga terlihat di data 15-menit live.

**Kurva Ekuitas vs IHSG:**
- U1: [`output/research_r1/r1b_equity_u1.png`](../output/research_r1/r1b_equity_u1.png)
- U2: [`output/research_r1/r1b_equity_u2.png`](../output/research_r1/r1b_equity_u2.png)

### 4.3 Sinyal Dilewati per Alasan (`E-main`)

| Universe | Total Sinyal Mentah | Diambil (Trade) | `skip_same_ticker` | `skip_slots_full` | `skip_cash` | `skip_cluster` |
|---|---:|---:|---:|---:|---:|---:|
| **U1 (11 saham)** | 1.419 | 611 (`43,1%`) | 352 | 161 | 295 | 0 |
| **U2 (`Rp100 M`)** | 1.877 | 640 (`34,1%`) | 496 | 497 | 244 | 0 |

*(Catatan: `skip_cash` meningkat di tahun-tahun akhir karena penyusutan ekuitas menyebabkan saldo kas sering tidak cukup membeli lot slot penuh/saham berharga tinggi.)*

### 4.4 Breakdown per Tahun (U1, U2, dan IHSG)

| Tahun | U1 Return | U1 PnL (Rp) | U1 Trade / WR / PF | U2 Return | U2 PnL (Rp) | U2 Trade / WR / PF | IHSG Return |
|---|---:|---:|---|---:|---:|---|---:|
| 2021 *(Sep–Des)* | −13,87% | −2.496.034 | 29 / 44,8% / 0,35 | −3,75% | −674.961 | 21 / 52,4% / 0,66 | +8,28% |
| **2022** | **−10,03%** | −1.554.687 | 170 / 49,4% / 0,93 | −59,35% | −10.282.625 | 196 / 41,8% / 0,67 | +4,09% |
| **2023** | **−44,83%** | −6.252.774 | 155 / 49,0% / 0,64 | +1,97% | +138.927 | 103 / 44,7% / 0,99 | +6,16% |
| **2024** | **−30,67%** | −2.360.856 | 139 / 50,4% / 0,73 | +10,83% | +777.405 | 131 / 45,8% / 1,06 | −2,65% |
| **2025** *(s/d Nov)* | **−51,26%** | −2.735.058 | 118 / 46,6% / 0,62 | +4,03% | +320.671 | 189 / 50,8% / 1,02 | +20,18% |

### 4.5 Breakdown per Ticker (U1 Lengkap & U2 Top-5 / Bottom-5)

**U1 (11 Saham Live):**

| Ticker | Trade | WR (%) | Avg Net (%) | Median Net (%) | PF | Total PnL (Rp) |
|---|---:|---:|---:|---:|---:|---:|
| `RAJA` | 67 | 56,7% | +0,42% | +0,59% | 1,07 | +320.336 |
| `PTRO` | 49 | 51,0% | −0,03% | +0,17% | 0,94 | −281.201 |
| `DEWA` | 56 | 50,0% | −0,31% | −0,09% | 0,88 | −656.634 |
| `ESSA` | 84 | 51,2% | −0,23% | +0,49% | 0,91 | −911.439 |
| `BUMI` | 91 | 48,4% | −0,20% | −0,04% | 0,89 | −926.987 |
| `SMGR` | 18 | 33,3% | −1,72% | −0,95% | 0,51 | −937.956 |
| `ENRG` | 64 | 48,4% | −0,25% | −0,19% | 0,77 | −1.057.104 |
| `UNVR` | 27 | 40,7% | −1,50% | −0,52% | 0,26 | −1.615.299 |
| `INET` | 38 | 50,0% | −0,64% | +0,19% | 0,32 | −2.361.961 |
| `PSAB` | 66 | 48,5% | −0,91% | −0,21% | 0,47 | −3.017.774 |
| `BRPT` | 51 | 41,2% | −1,36% | −0,35% | 0,44 | −3.953.392 |

*(10 dari 11 saham U1 merugi setelah biaya; hanya `RAJA` positif tipis `PF 1,07`.)*

**U2 (Top 5 & Bottom 5 dari 47 Ticker Aktif):**
- **Top 5:** `DSSA` (13 trade, PF `8,77`, `+Rp1.933.744`), `IATA` (4, PF `2,70`, `+Rp1.312.716`), `ADRO` (41, PF `1,40`, `+Rp1.201.902`), `TPIA` (19, PF `1,58`, `+Rp1.061.024`), `CUAN` (22, PF `1,32`, `+Rp750.591`).
- **Bottom 5:** `BIPI` (18, PF `0,21`, `−Rp2.544.416`), `INCO` (15, PF `0,18`, `−Rp2.052.424`), `BRMS` (46, PF `0,67`, `−Rp1.981.101`), `SLIS` (5, PF `0,00`, `−Rp1.831.263`), `GOTO` (99, PF `0,86`, `−Rp1.337.626`).

### 4.6 Breakdown per Kluster & Tipe Sinyal

**U1 per Kluster:**

| Kluster | Trade | WR (%) | Avg Net (%) | PF | Total PnL (Rp) |
|---|---:|---:|---:|---:|---:|
| `HAPSORO_ENERGY` (`RAJA`) | 67 | 56,7% | +0,42% | 1,07 | +320.336 |
| `BARITO_ENERGY` (`PTRO`) | 49 | 51,0% | −0,03% | 0,94 | −281.201 |
| `ESSA` | 84 | 51,2% | −0,23% | 0,91 | −911.439 |
| `CEMENT` (`SMGR`) | 18 | 33,3% | −1,72% | 0,51 | −937.956 |
| `UNVR` | 27 | 40,7% | −1,50% | 0,26 | −1.615.299 |
| `INET` | 38 | 50,0% | −0,64% | 0,32 | −2.361.961 |
| `BAKRIE` (`BUMI/DEWA/ENRG`) | 211 | 48,8% | −0,24% | 0,86 | −2.640.724 |
| `PSAB` | 66 | 48,5% | −0,91% | 0,47 | −3.017.774 |
| `BARITO` (`BRPT`) | 51 | 41,2% | −1,36% | 0,44 | −3.953.392 |

*(Pada U2, kluster teratas adalah `BARITO` `78` trade PF `1,26` `+Rp2,32 jt`, `DSSA` `+Rp1,93 jt`, `IATA` `+Rp1,31 jt`; kluster terburuk `BIPI −Rp2,54 jt`, `INCO −Rp2,05 jt`, `BAKRIE/BRMS −Rp1,98 jt`.)*

**Per Tipe Sinyal (U1 & U2):**

| Universe | Tipe Sinyal | Trade | WR (%) | Avg Net (%) | Median Net (%) | PF | Total PnL (Rp) |
|---|---|---:|---:|---:|---:|---:|---:|
| **U1** | `ganda` | 95 | 54,7% | 0,00% | +0,36% | 1,12 | +1.172.758 |
| **U1** | `drawdown` | 124 | 49,2% | −0,60% | −0,04% | 0,66 | −4.578.102 |
| **U1** | `ret2d` | 392 | 47,2% | −0,50% | −0,18% | 0,66 | −11.994.065 |
| **U2** | `drawdown` | 145 | 52,4% | +0,02% | +0,26% | 1,14 | +1.818.667 |
| **U2** | `ganda` | 138 | 39,1% | −0,39% | −1,18% | 0,80 | −4.175.662 |
| **U2** | `ret2d` | 357 | 46,2% | −0,47% | −0,45% | 0,77 | −7.363.588 |

---

## 5. Pembanding (§6.3 — Kontrol H3 & H4)

| Pembanding | U1 (`n = 611`) | U2 (`n = 640`) |
|---|---|---|
| **GABUNGAN (`E-main`, net 0,8%)** | Avg **`−0,440%`** / med `−0,052%` / Akun **`−85,55%`** | Avg **`−0,340%`** / med `−0,399%` / Akun **`−54,00%`** |
| **Entry Acak (`200×`/trade, ticker & tahun sama, exit & biaya sama, seed `20261201`)** | Avg **`−0,236%`** / WR `45,4%` / PF `0,90` (`122.200` undian) | Avg **`−0,403%`** / WR `45,6%` / PF `0,83` (`128.000` undian) |
| **Selisih GABUNGAN − Acak (Bootstrap `10.000×` CI95)** | **`−0,204 pp`**; CI95 **`[−0,673, +0,287] pp`** (`p = 0,790`) → **H3 GAGAL** | **`+0,063 pp`**; CI95 **`[−0,451, +0,580] pp`** (`p = 0,410`) |
| **Beli-Diamkan jendela entry→exit sama (net 0,8%)** | Avg **`−0,425%`** / med `−0,800%` / WR `43,5%` → **H4 GAGAL** | Avg **`−0,182%`** / med `−0,800%` / WR `42,8%` |
| **Beli-Diamkan tahan tetap 10 hari bursa (net 0,8%)** | Avg **`+0,967%`** / med `−0,800%` / WR `46,5%` | Avg **`+0,476%`** / med `−1,501%` / WR `44,4%` |
| **IHSG periode penuh (`2021-09-02` → `2025-11-28`)** | **`+39,99%`** (CAGR `+8,26%`, Max DD `−24,51%`) → **H4 GAGAL** | **`+39,99%`** |
| **IHSG di jendela tiap trade** | Avg `+0,010%` / med `+0,071%` | Avg `+0,090%` / med `+0,127%` |

**Temuan diagnostik penting dari tabel pembanding:**
1. **Trigger tidak memberi keunggulan statistik (H3):** Di U1 maupun U2, CI95 selisih GABUNGAN terhadap entry acak mencakup nol (`[−0,67, +0,29]` dan `[−0,45, +0,58]`), sehingga sinyal jatuh 2 hari `−5%` / drawdown 20 hari `−20%` tidak terbukti lebih baik dari membeli di hari acak bila dipasangkan dengan mesin exit saat ini.
2. **Mesin exit ketat + biaya memotong potensi pantulan:** Tahan tetap 10 hari bursa pada sinyal yang sama justru menghasilkan rata-rata bersih positif (**`+0,967%`** di U1 dan **`+0,476%`** di U2), sedangkan mesin exit ketat (`SL −3,5%`, `TS +2%/2%`, rata-rata tahan 2,35 hari) justru memaksa realisasi rugi dan menggerus ekuitas lewat perputaran biaya transaksi `0,8%` sebanyak 611 kali.

---

## 6. Uji Sensitivitas (§7 — U1, `E-main`, Rp18 Juta)

*(Hanya untuk mengukur kestabilan; DILARANG dipakai memilih parameter.)*

| Dimensi | Nilai | Trade | WR (%) | Avg Net (%) | PF | Total Return | Ekuitas Akhir | Max DD (%) | PF ≥ 1,2? |
|---|---|---:|---:|---:|---:|---:|---:|---:|:---:|
| Biaya round-trip | `0,4%` | 692 | 52,9% | −0,09% | 0,95 | −23,70% | Rp13.733.582 | −60,86% | Tidak |
| Biaya round-trip | **`0,8%` (default)** | **611** | **48,8%** | **−0,44%** | **0,74** | **−85,55%** | **Rp2.600.591** | **−89,34%** | **Tidak** |
| Biaya round-trip | `1,2%` | 573 | 44,9% | −0,71% | 0,61 | −96,53% | Rp624.633 | −96,60% | Tidak |
| Stop loss | `−3,0%` | 616 | 47,9% | −0,45% | 0,74 | −84,64% | Rp2.765.436 | −88,53% | Tidak |
| Stop loss | **`−3,5%` (default)** | **611** | **48,8%** | **−0,44%** | **0,74** | **−85,55%** | **Rp2.600.591** | **−89,34%** | **Tidak** |
| Stop loss | `−4,0%` | 620 | 49,0% | −0,36% | 0,79 | −73,38% | Rp4.790.770 | −81,84% | Tidak |
| Pullback trailing | `1,5%` | 624 | 51,1% | −0,48% | 0,76 | −78,71% | Rp3.831.422 | −84,60% | Tidak |
| Pullback trailing | **`2,0%` (default)** | **611** | **48,8%** | **−0,44%** | **0,74** | **−85,55%** | **Rp2.600.591** | **−89,34%** | **Tidak** |
| Pullback trailing | `2,5%` | 604 | 47,4% | −0,51% | 0,74 | −83,01% | Rp3.058.911 | −87,73% | Tidak |
| Aktivasi trailing | `+1,0%` | 641 | 45,9% | −0,38% | 0,77 | −78,45% | Rp3.878.523 | −81,77% | Tidak |
| Aktivasi trailing | **`+2,0%` (default)** | **611** | **48,8%** | **−0,44%** | **0,74** | **−85,55%** | **Rp2.600.591** | **−89,34%** | **Tidak** |
| Aktivasi trailing | `+3,0%` | 618 | 54,7% | −0,34% | 0,84 | −58,40% | Rp7.487.328 | −76,49% | Tidak |
| Jumlah slot | `2 × Rp9 jt` | 506 | 47,6% | −0,56% | 0,67 | −92,91% | Rp1.276.017 | −95,00% | Tidak |
| Jumlah slot | **`3 × Rp6 jt` (default)** | **611** | **48,8%** | **−0,44%** | **0,74** | **−85,55%** | **Rp2.600.591** | **−89,34%** | **Tidak** |
| Jumlah slot | `4 × Rp4,5 jt` | 669 | 48,3% | −0,52% | 0,73 | −82,02% | Rp3.236.137 | −86,54% | Tidak |
| Cluster cap | **`off` (default)** | **611** | **48,8%** | **−0,44%** | **0,74** | **−85,55%** | **Rp2.600.591** | **−89,34%** | **Tidak** |
| Cluster cap | `1` | 603 | 47,6% | −0,62% | 0,75 | −81,69% | Rp3.296.605 | −85,71% | Tidak |

**Status kestabilan (§7):** **`RAPUH`** — **`0/17` sel** mencapai `PF ≥ 1,2` (bahkan `0/17` mencapai `PF ≥ 1,0`, termasuk pada biaya minimal `0,4%` tanpa slippage sekalipun yang tetap rugi `−23,70%` / `PF 0,95`). Kegagalan strategi ini bersifat struktural, bukan akibat satu nilai parameter tertentu.

---

## 7. Keterbatasan Wajib

1. **Aproksimasi bar harian terhadap mesin exit 15-menit:** Data 15-menit hanya tersedia mulai `2026-08-26`, sehingga uji 2021–2025 wajib memakai bar harian. Pada kalibrasi A1/A2, **`52,6%` (`142/270`)** exit 15m terjadi lewat *trailing stop* intraday pada hari `T+1` yang tidak bisa direplikasi persis oleh bar harian, dan korelasi `D-close` (`0,6171`) hanya melewati ambang `0,60` dengan margin tipis (turun ke `0,5964` bila entry memakai penutupan 16:00 tanpa penyetaraan harga 15:45). Namun ketiga varian harian (`D-close`, `D-low`, `D-mid`) maupun replay 15m jujur forward Agu–Nov 2026 (`−0,74%` net) semuanya menunjuk arah negatif yang sama.
2. **Bias seleksi pada U1:** 11 saham U1 dipilih sebelumnya memakai data 2021–2026; meski diuntungkan oleh bias seleksi (*in-sample selection bias*), U1 tetap gagal berat (`PF 0,74`, `−85,55%`).
3. **Survivorship bias pada U2:** Daftar 130 ticker di `stock_prices` dikumpulkan dari watchlist/mover aktif proyek tanpa saham yang telah delisting pada 2021–2025, sehingga angka U2 (`PF 0,85`, `−54,00%`) cenderung sedikit lebih optimistis daripada populasi BEI sebenarnya.
4. **Penyesuaian harga Tahap 2 (`quant/research_r1/price_adjustments.json`) & audit `|ret| ≥ 15%`:** Sebanyak `11` aturan penyesuaian skala (mencakup `BNBR`, `MINA`, `COCO`, `INET`, `PACK`, `SINI`, `ENRG`, `VKTR`) diterapkan hanya pada cache riset (`prices_daily.csv`, `124.129` baris setelah buang 363 baris beku `BNBR`). Audit A3 pasca-penyesuaian mencatat `high<low = 0`, `close` di luar `[low,high] = 0`, `price<=0 = 0`, `jumps > 35% = 2` (keduanya ARA riil `+35,0%` pada `MINA 2025-03-20` & `SWID 2025-07-29`), dan **`1.285` hari dengan `|ret| ≥ 15%`** di seluruh 130 ticker (umumnya ARA/ARB saham bervolatilitas tinggi BEI).
5. **Sinyal dilewati & eksekusi lot riil:** Pada U1, `808` dari `1.419` sinyal (`56,9%`) dilewati karena posisi sama masih terbuka, 3 slot penuh, atau kas tidak cukup. Selain itu, simulasi tidak memodelkan antrean bid/offer ARB *lock* (di mana order jual SL sebenarnya bisa gagal tereksekusi di hari yang sama), sehingga hasil riil bisa lebih buruk lagi.
6. **Amandemen bertanggal:** Seluruh perubahan metodologi dari R1 ke R1-B dicatat dan di-commit di `docs/research/R1_PLAN_gabungan_oos_2021_2025.md` (`99d4e41`) *sebelum* eksekusi kalibrasi maupun OOS; tidak ada ambang H1–H6, universe, atau periode yang diubah setelah hasil keluar.

---

## 8. Implikasi untuk Challenge Modal Riil Rp18 Juta

- **Keputusan konkret:** **TUNDA challenge Rp18 juta** pada strategi `GABUNGAN` (jangan mengeksekusi uang riil pada sinyal GABUNGAN saat ini).
- **Konsistensi bukti:** Hasil OOS 2021–2025 (`−85,55%`, PF `0,74`, `0/6` hipotesis lulus, `0/17` sel sensitivitas untung) sepenuhnya sejalan dengan hasil restatement 15-menit jujur forward Agu–Nov 2026 (`−0,74%` net, PF `0,67`, ekuitas forward `−Rp5,32 jt`). Profit `+2.895%` / `PF ~3,8` pada laporan lama terbukti semu akibat bug *hindsight peak*, *nominal fill*, dan tidak diperhitungkannya biaya transaksi.
- **Arah riset selanjutnya (tanpa menyentuh kode live sekarang):** Sebelum merancang strategi pengganti, fakta bahwa *buy-and-hold* 10 hari pada sinyal yang sama masih positif (`+0,97%` U1 / `+0,48%` U2) sementara *trailing stop* 2% + SL −3,5% menghancurkan return menunjukkan perlunya merancang ulang struktur frekuensi transaksi dan lebar exit (atau menguji hipotesis strategi lain sejak nol dengan protokol OOS + biaya riil yang sama ketatnya).

---

## 9. Cara Reproduksi

```bash
cd "/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app"

# 1. Ekspor cache & terapkan price_adjustments.json (A3) + audit |ret| >= 15%
python3 quant/research_r1/load_data.py

# 2. Jalankan unit test simulator (10/10 lulus, termasuk A1/A2/A3)
python3 -m pytest quant/research_r1/ -v

# 3. Jalankan gerbang kalibrasi R1-B terhadap ground truth 15m exit_engine (A1/A2)
python3 quant/research_r1/calibrate.py

# 4. Jalankan uji utama OOS 2021-2025, pembanding, sensitivitas, & grafik ekuitas
python3 quant/research_r1/run_r1b.py
```

Artifak angka tersimpan di `output/research_r1/`:
- `calibration_r1b_summary.json`, `calibration_r1b_top20_diffs.csv`
- `r1b_summary.json`, `r1b_sensitivity_u1.csv`, `r1b_trades_u1.csv`, `r1b_trades_u2.csv`
- `r1b_equity_u1.png`, `r1b_equity_u2.png`
- `data_quality_audit.json`, `data_quality_per_ticker.csv`

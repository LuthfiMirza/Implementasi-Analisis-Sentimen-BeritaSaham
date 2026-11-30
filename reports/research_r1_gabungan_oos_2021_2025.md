# Laporan Riset R1 — Uji GABUNGAN 2021–2025 (Akun Rp18 Juta)

> **Tanggal Eksekusi:** 30 November 2026
> **Plan Acuan:** [`docs/research/R1_PLAN_gabungan_oos_2021_2025.md`](../docs/research/R1_PLAN_gabungan_oos_2021_2025.md) (commit `32170ee`)
> **Status Eksekusi:** **BERHENTI DI GERBANG KALIBRASI (§6.1)** — Uji utama 2021–2025 (`U1`/`U2`, pembanding, dan sensitivitas) **TIDAK dijalankan** sesuai aturan titik berhenti §6.1 & §10.
> **Kepatuhan Read-Only:** Tidak ada satu pun file kode produksi, tabel MySQL, jadwal scheduler, maupun pesan Telegram yang diubah/dikirim.

---

## 1. Vonis & Status Hipotesis H1–H6

### Vonis R1 Saat Ini: **BERHENTI DI KALIBRASI (§6.1 GAGAL) — REKOMENDASI: TUNDA CHALLENGE Rp18 JUTA**

Sesuai aturan §6.1 & §10 Plan R1 (*"Kalau kalibrasi GAGAL: berhenti, laporkan penyebab, jangan lanjut ke 2021–2025. Kirim laporan kalibrasi saja ke user"*), uji 2021–2025 **tidak boleh** dijalankan karena gerbang kalibrasi gagal pada 3 dari 5 ambang kunci. Lebih krusial lagi, audit forensik kalibrasi membongkar bahwa **catatan profit forward di DB `trades` (`+2,41%` s/d `+2,47%`/trade) ternyata terdistorsi oleh bug *hindsight/lookahead* & hilangnya *gap-down slippage* di `check_trailing_stop.py`**.

| ID | Hipotesis (Dikunci di §2) | Ambang Lulus | Status |
|---|---|---|---|
| **H1** | GABUNGAN profit setelah biaya di U1 (11 saham) | PF ≥ 1,5 & total return > 0 | **BELUM DIUJI** *(berhenti di §6.1)* |
| **H2** | Tidak bergantung satu tahun bagus | Tidak ada tahun < −10%; min 3/4 tahun > 0 | **BELUM DIUJI** *(berhenti di §6.1)* |
| **H3** | Trigger unggul vs entry acak | Selisih ≥ +0,5 pp & CI95 > 0 | **BELUM DIUJI** *(berhenti di §6.1)* |
| **H4** | Mengalahkan pasif (IHSG & beli-diamkan) | Return > IHSG & avg/trade > beli-diamkan | **BELUM DIUJI** *(berhenti di §6.1)* |
| **H5** | Tidak bergantung pemilihan saham (U2) | U2 PF ≥ 1,3 & total return > 0 | **BELUM DIUJI** *(berhenti di §6.1)* |
| **H6** | Risiko wajar untuk akun kecil | Max drawdown ≤ 25% | **BELUM DIUJI** *(berhenti di §6.1)* |

---

## 2. Ringkasan Awam (5 Kalimat)

1. Uji utama 2021–2025 **sengaja dihentikan di tahap kalibrasi (§6.1)** karena hasil simulasi harian (`rata-rata −0,61%/trade`) tidak cocok dengan catatan DB forward Agu–Nov 2026 (`rata-rata +2,41%/trade`, korelasi `0,637` < ambang `0,70`).
2. Audit mendalam pada **208 trade forward** dengan bar 15 menit asli (`intraday_prices`) menemukan kabar yang jauh lebih penting: **keuntungan "+2,47%/trade" di DB ternyata menggelembung akibat bug lookahead & tanpa slippage gap-down** pada script penutup posisi lama (`check_trailing_stop.py`).
3. Ketika 208 trade forward yang sama dihitung ulang secara jujur dan kronologis pakai harga penutupan bar 15 menit asli, **rata-rata profitnya turun drastis dari `+2,47%` menjadi hanya `+0,28%` kotor — atau `−0,52%` RUGI bersih setelah dipotong biaya transaksi `0,8%`** (win rate `46,6%`).
4. Akar penggelembungan itu berasal dari **135 dari 214 trade (63,1%)** yang telat tercatat di DB (`≥ 1` hari setelah tanggal beli) lalu ditutup memakai puncak tertinggi di masa depan (melewati stop-loss yang seharusnya sudah kena duluan, seperti kasus BUMI/DEWA/BRPT/INET 19 Okt yang gap-down −6,4% tapi dicatat untung +12% s/d +23%), serta pencatatan stop-loss pas di `−3,50%` tanpa gap-down.
5. **Implikasi langsung untuk uang riil Anda:** **Challenge modal riil Rp18 juta 1 Desember 2026 sebaiknya DITUNDA dulu** sampai bug mesin exit live diperbaiki dan strategi dibuktikan benar-benar profit setelah biaya pada data kronologis bersih.

---

## 3. Hasil Kalibrasi (§6.1) & Audit Forensik

Periode kalibrasi: entry `2026-08-12` s/d `2026-11-27` (`214` trade closed `strategy_label='gabungan'`, `notes NOT LIKE 'SIMULASI%'`). Sumber data: `output/research_r1/calibration_summary.json`.

### 3.1 Tabel Gerbang Kalibrasi (§6.1)

| Kriteria §6.1 | Ambang Wajib | Hasil Terukur | Status |
|---|---:|---:|---|
| Kecocokan sinyal: DB ada di Simulator (`live-stagger`) | ≥ 85,0% | **99,07%** (`212 / 214`) | **LULUS** |
| Kecocokan sinyal: Simulator ada di DB (`live-stagger`) | ≥ 85,0% | **75,71%** (`212 / 280`) | **GAGAL** *(tapi **99,64%** cocok dgn `tracker.sqlite3`: `279/280`!)* |
| Harga entry: median \|selisih\| | ≤ 1,00% | **0,000%** | **LULUS** |
| Exit: korelasi `pnl_percent` DB vs Simulator (`E-main` / `E-notime`) | ≥ 0,70 | **0,6373** | **GAGAL** |
| Exit: kecocokan arah (untung/rugi) | ≥ 80,0% | **72,17%** | **GAGAL** |

*Catatan `E-main` vs `E-notime`*: Pada periode kalibrasi `212` trade cocok, **`E-main` dan `E-notime` menghasilkan angka identik** (`0` trade menyentuh `time_target` 10 hari; rata-rata hold simulator `1,57` hari vs DB `2,83` hari). `E-optimistic` justru memperburuk korelasi menjadi `0,4843` (`signMatch 75,94%`, `sim avg −1,17%`).

### 3.2 Penjelasan Akar Masalah #1: Kenapa `Sim-in-DB` Hanya 75,7% (68 Sinyal Hilang di DB)?

- **Mesin trigger & entry `rules.py` sebenarnya sangat presisi:** `212 / 214` (`99,07%`) trade DB ditemukan persis (median selisih harga entry `0,000%`; 2 selisih minor hanya `ENRG@2026-09-29` & `ENRG@2026-09-30`), dan **`279 / 280` (`99,64%`) sinyal simulator ada di `quant/drawdown_bounce_tracker/tracker.sqlite3`**!
- Dari `68` sinyal simulator (`live-stagger`) yang tidak masuk ke tabel MySQL `trades`: **`67` sinyal sebenarnya terdeteksi oleh `detect_signal.py` (tercatat di `tracker.sqlite3`)**, namun tidak pernah masuk ke MySQL `trades` — terkonsentrasi pada tanggal-tanggal krisis/gangguan sinkronisasi Laravel (`14 Okt` = 8 sinyal, `16 Okt` = 5, `22–23 Okt` = 10, `26–27 Okt` = 9, `16–17 Sep` = 8) serta blacklist `PSAB` (`20 Nov`). Hanya `1` sinyal yang tidak ada di `tracker.sqlite3`.

### 3.3 Penjelasan Akar Masalah #2 (TEMUAN KRITIS): Distorsi Lookahead & Slippage pada DB Forward `trades`

Untuk memastikan apakah ketimpangan profit (`DB +2,41%` vs `Daily Sim −0,61%`) murni akibat keterbatasan data harian atau ada masalah di DB, seluruh **208 trade forward** dengan data bar 15 menit (`entry_date >= 2026-08-26`, sumber `intraday_prices`) disimulasikan ulang secara **kronologis murni** (berhenti di pemicu PERTAMA, SL −3,5%, TS 2% aktif setelah +2%, tanpa biaya):

| Metode Evaluasi Exit (`n = 208` trade, `>= 26 Agu 2026`) | Avg Return Gross | Estimasi Net (−0,8% biaya) | Win Rate | Jumlah Stop Loss | Korelasi vs DB |
|---|---:|---:|---:|---:|---:|
| **Tercatat di DB `trades` (baseline forward lama)** | **`+2,47%`** | *belum potong biaya* | `56,2%` | `78` | `1,0000` |
| **15m Kronologis Jujur — Nominal Fill** (`SL=−3,5%`, `TS=Peak×0,98`) | `+1,31%` | `+0,51%` | — | `75` | — |
| **15m Kronologis Jujur — Close Bar 15m Aktual (ada gap-down)** | **`+0,28%`** | **`−0,52%` (RUGI)** | **`46,6%`** | `75` | `0,6095` |
| **15m Kronologis Jujur — Low Bar 15m (`low <= SL`)** | `−0,90%` | `−1,70%` (RUGI) | `47,6%` | `87` | — |
| **Simulator Harian R1 §5.4 (`E-main`, `low <= SL`)** | `−0,55%` | `−1,35%` (RUGI) | `31,2%` | `130` | `0,6373` |

Pemisahan **trade tepat waktu vs trade telat dibuat** membuktikan akar bug secara langsung:

| Kelompok Trade (`n = 208`) | Jumlah | DB Avg Gross | 15m Nominal Fill | 15m Actual Close | Korelasi(DB, 15m Actual) |
|---|---:|---:|---:|---:|---:|
| **Dibuat tepat waktu (`created_date <= entry_date`)** | `75` | `+2,06%` | `+0,90%` | **`+0,05%`** | **`0,8565`** |
| **Dibuat terlambat (`>= 1 hari` setelah `entry_date`)** | `133` | `+2,71%` | — | **`+0,41%`** | **`0,4992`** |

**Tiga penyebab teknis yang terkonfirmasi di kode produksi (`check_trailing_stop.py`):**
1. **Lookahead / Hindsight Peak pada Trade Terlambat (`135 / 214 = 63,1%` trade DB dibuat `≥ 1` hari terlambat, `87` trade `≥ 2` hari terlambat):** Di `check_trailing_stop.py` baris 143–193, trailing stop (Lapis 2) diperiksa *sebelum* blok `else:` stop-loss (Lapis 1) lintas seluruh rentang hari, dan baris 162 (`if best_trig is None or r_peak > best_trig["peak"]`) memilih **puncak tertinggi di masa depan**, bukan exit kronologis pertama. Akibatnya:
   - Trade `#754 BUMI`, `#757 DEWA`, `#759 BRPT`, `#777 INET` (entry `19 Okt`) semuanya mengalami **gap-down −6,4% s/d −6,9%** pada pembukaan `20 Okt` (`BUMI 125→117`, `DEWA 242→226`, `INET 174→162`), tetapi karena baru dievaluasi `27 Okt`, DB menutup semuanya sebagai `trailing_stop` **`+12,58%` s/d `+23,83%`**!
   - Trade `#865 PTRO` dan `#871 RAJA` (entry `6 Nov`, baru `created_at 10 Nov 15:19`) jebol SL pada `9 Nov` (`RAJA` tutup `378` = `−3,57%`), tetapi DB mencatat `trailing_stop` **`+23,84%` & `+13,50%`** berdasarkan lonjakan `10 Nov`!
2. **Nominal Fill Tanpa Slippage Gap-Down:** Di `check_trailing_stop.py` baris 289 & 323, `SYNC_ALERT_CLOSE` selalu mencatat harga target nominal (`sl_price = entry × 0,965` dan `ts_level = peak × 0,98`), bukan harga eksekusi aktual. Dari `81` stop-loss di DB, **`56` tercatat persis `−3,50%`** dan terburuk hanya `−3,68%`, padahal di pasar nyata BEI *gap-down* pagi kerap menembus `−5%` s/d `−7%`. Inilah penyebab pada `75` trade tepat waktu pun ada celah `+0,90%` (nominal) vs `+0,05%` (aktual).
3. **Kesenjangan Struktural Bar Harian (`low <= SL`) vs 15-Menit (`close <= SL`):** Bahkan terhadap `15m-ActualClose` yang bersih dari bug, simulator harian `low <= SL` masih terkena *morning flush shakeout* berlebih (`130` SL vs `75` SL; `corr = 0,5471`, `sign = 75,0%`). Artinya, aturan stop-loss berbasis `Close` 15-menit tidak dapat ditiru secara presisi hanya dengan `low <= SL` harian tanpa bias SL berlebih.

### 3.4 Tabel 20 Selisih Terbesar (`output/research_r1/calibration_top20_diffs.csv`)

| ID | Ticker | Entry | DB Exit | Sim Exit | DB Result | Sim Result | DB PnL | Sim PnL | Selisih |
|---:|---|---|---|---|---|---|---:|---:|---:|
| 865 | PTRO | 2026-11-06 | 2026-11-10 | 2026-11-09 | trailing_stop | stop_loss | +23,84% | −3,50% | −27,34 pp |
| 759 | BRPT | 2026-10-19 | 2026-10-27 | 2026-10-20 | trailing_stop | stop_loss | +23,83% | −3,50% | −27,33 pp |
| 939 | ENRG | 2026-11-26 | 2026-11-27 | 2026-11-30 | trailing_stop | end_of_data | +5,19% | +29,36% | +24,17 pp |
| 777 | INET | 2026-10-19 | 2026-10-27 | 2026-10-20 | trailing_stop | stop_loss | +14,90% | −6,90% | −21,80 pp |
| 754 | BUMI | 2026-10-19 | 2026-10-27 | 2026-10-20 | trailing_stop | stop_loss | +14,46% | −6,40% | −20,86 pp |
| 757 | DEWA | 2026-10-19 | 2026-10-27 | 2026-10-20 | trailing_stop | stop_loss | +12,58% | −6,61% | −19,19 pp |
| 871 | RAJA | 2026-11-06 | 2026-11-10 | 2026-11-09 | trailing_stop | stop_loss | +13,50% | −3,50% | −17,00 pp |
| 873 | RAJA | 2026-11-10 | 2026-11-11 | 2026-11-12 | trailing_stop | trailing_stop | +29,77% | +13,73% | −16,04 pp |
| 863 | BRPT | 2026-11-09 | 2026-11-10 | 2026-11-11 | trailing_stop | stop_loss | +9,71% | −3,50% | −13,21 pp |
| 762 | SMGR | 2026-10-20 | 2026-10-27 | 2026-10-21 | trailing_stop | stop_loss | +8,61% | −3,50% | −12,11 pp |
| 761 | SMGR | 2026-10-19 | 2026-10-27 | 2026-10-21 | trailing_stop | trailing_stop | +17,07% | +6,39% | −10,68 pp |
| 885 | BRPT | 2026-11-11 | 2026-11-13 | 2026-11-12 | trailing_stop | stop_loss | +5,69% | −4,58% | −10,27 pp |
| 700 | INET | 2026-09-14 | 2026-09-18 | 2026-09-15 | trailing_stop_1pct | stop_loss | +6,21% | −3,50% | −9,71 pp |
| 738 | ENRG | 2026-10-01 | 2026-10-07 | 2026-10-05 | trailing_stop | stop_loss | +6,13% | −3,50% | −9,63 pp |
| 723 | DEWA | 2026-10-01 | 2026-10-06 | 2026-10-05 | trailing_stop_1pct | trailing_stop | +9,52% | +0,35% | −9,17 pp |
| 839 | BUMI | 2026-11-04 | 2026-11-05 | 2026-11-06 | trailing_stop | trailing_stop | +5,60% | −3,45% | −9,05 pp |
| 925 | ENRG | 2026-11-20 | 2026-11-24 | 2026-11-23 | trailing_stop | stop_loss | +5,33% | −3,50% | −8,83 pp |
| 935 | BRPT | 2026-11-25 | 2026-11-26 | 2026-11-30 | trailing_stop | trailing_stop | +12,66% | +21,26% | +8,60 pp |
| 890 | PTRO | 2026-11-13 | 2026-11-16 | 2026-11-16 | trailing_stop | stop_loss | +4,94% | −3,50% | −8,44 pp |
| 867 | PTRO | 2026-11-10 | 2026-11-11 | 2026-11-11 | trailing_stop | stop_loss | +4,86% | −3,50% | −8,36 pp |

---

## 4. Lampiran Pemeriksaan Kualitas Data (§3.1 & §3.4)

Hasil lengkap tersimpan di `output/research_r1/data_quality_audit.json` dan `output/research_r1/data_quality_per_ticker.csv`.

- **Audit `source IS NULL` (`17.231` baris):** Ditemukan `499` baris setelah `2021-09-02` yang ternyata berisi tanggal **hari libur/akhir pekan** (Sabtu, Minggu, 17 Agustus, 1 Juni) dengan `0` tumpang-tindih terhadap `yahoo_history_incremental`. Sesuai §3.1, R1 menggunakan **hanya `source = 'yahoo_history_incremental'`** (`124.492` baris, `130` ticker, `2021-09-02` s/d `2026-11-30`).
- **Pemeriksaan integritas OHLC (`124.492` baris):** `high < low = 0`, `close` di luar `[low, high] = 0`, `price <= 0 = 0`, `volume = 0` sebanyak `3.570` baris (terutama saham suspensi/tidak aktif).
- **11 Ticker U1:** Seluruhnya bersih (`0` gap > 12 hari kalender, split `PTRO` 10:1 Jan 2025 & `RAJA` 5:1 Jul 2026 sudah disesuaikan Yahoo di `stock_prices`). `INET` mulai `2023-07-24` (IPO, 807 baris).
- **Audit Lonjakan `|ret| > 35%` (`10` kandidat di 130 ticker):**
  - `INET` (`2025-01-30`), `MINA` (`2025-03-10`, `2025-03-20`), `SWID` (`2025-07-29`): kenaikan tepat **`+35,00%`** (batas ARA BEI saham < Rp200, bukan split).
  - `INET` (`2025-12-29`), `PACK` (`2026-01-12`), `BNBR` (`2026-05-18`), `COCO` (`2026-06-29`): di luar jendela utama `2021–2025-11-28` dan di luar jendela kalibrasi `Agu–Nov 2026`.
  - **2 penyesuaian cache-only** (DB tidak disentuh) di `quant/research_r1/load_data.py`:
    1. `BNBR < 2023-02-16`: menghapus `363` baris beku (`close = 3.800`, `volume = 0`) sebelum perdagangan aktif di Rp71.
    2. `COCO < 2025-09-30`: faktor penyesuaian HMETD `500,0 / 184,52 = 2,7097` untuk ex-date Rights Issue `2025-09-30`.

---

## 5. Implikasi untuk Challenge Rp18 Juta & Langkah Berikutnya

1. **Rekomendasi Konkret:** **TUNDA Challenge modal riil Rp18 juta (1 Desember 2026)** sampai masalah integritas mesin exit diselesaikan dan uji OOS ulang lulus. Jangan mempertaruhkan modal riil berdasarkan angka DB forward `+2,47%` yang terbukti mengandung *hindsight bias* dan tanpa *gap-down slippage*.
2. **Perbaikan Kode Live (di sesi terpisah setelah persetujuan user):**
   - Perbaiki `check_trailing_stop.py`: evaluasi bar 15 menit secara **kronologis murni** (hentikan di pemicu PERTAMA, periksa SL dan TS di loop bar yang sama secara berurutan — bukan TS dulu lintas seluruh hari, dan jangan pakai `r_peak > best_trig["peak"]`).
   - Catat harga exit aktual (`bar["Close"]` saat terpicu atau `min(open, SL)` saat gap-down), bukan harga target nominal `entry × 0,965` yang menyembunyikan slippage.
3. **Amandemen Plan R1 (setelah keputusan user):**
   - Kalibrasi ulang simulator R1 terhadap **ground truth 15-menit kronologis aktual** (bukan terhadap catatan DB lama yang tercemar lookahead), dan putuskan secara eksplisit apakah aturan live akan tetap `15m Close <= SL` atau memakai `auto-cut broker intraday` agar simulator harian R1 selaras sebelum melanjutkan uji `2021–2025`.

---

## 6. Cara Reproduksi

```bash
cd "/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app"
python3 quant/research_r1/load_data.py
python3 -m pytest quant/research_r1/test_rules.py -v
python3 quant/research_r1/calibrate.py   # exit code 2 = gagal gerbang kalibrasi §6.1
```

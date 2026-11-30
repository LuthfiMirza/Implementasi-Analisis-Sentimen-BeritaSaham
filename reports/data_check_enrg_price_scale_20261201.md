# Laporan Pemeriksaan Skala Harga ENRG & Audit 130 Ticker — Fase R3 Tahap 2

> **Tanggal**: 30 November 2026 (acuan laporan `2026-12-01`)
> **Plan Acuan**: [`docs/research/R3_PLAN_ui_enrg_r1b.md`](../docs/research/R3_PLAN_ui_enrg_r1b.md) (Tahap 2)
> **Sifat**: **Read-only.** Tidak ada perubahan pada `stock_prices`, `intraday_prices`, `trades`, maupun kolom `honest_*`.
> **Keluaran Mesin untuk Tahap 3**: [`quant/research_r1/price_adjustments.json`](../quant/research_r1/price_adjustments.json)

---

## 1. Jawaban 4 Pertanyaan Utama (§2.2)

### 1.1 Aksi korporasi apa yang terjadi di ENRG akhir Sep – awal Okt 2026, dan berapa rasionya?
- **Aksi korporasi**: **Rights Issue IV (PMHMETD IV) ENRG senilai Rp 4,12 Triliun** (harga pelaksanaan Rp 310/saham, persetujuan efektif OJK diberitakan 27 Sep 2026; **Cum Date = Jumat 2 Okt 2026**, **Ex Date = Senin 5 Okt 2026**).
  - Bukti berita lokal (`news_articles`): *"Lampu Hijau OJK, ENRG Rights Issue IV Rp4,12T, Ini Jadwal Lengkapnya"* (27 Sep 2026), *"IHSG Lanjut Koreksi 6 Hari, ENRG dan VKTR Menarik Dipantau Jelang Cum Date Right Issue"* (1 Okt 2026), *"Rights Issue ENRG: Valuasi dan Strategi ENRG-R"* (5 Okt 2026).
  - Bukti harga resmi BEI (`idx_daily_summaries`, unadjusted):
    - `2026-10-02` (Cum Date): Close **`1.440`**
    - `2026-10-05` (Ex Date): Open **`1.080`**, Close **`1.030`**
- **Faktor penyesuaian (rasio)**: **`1,354235×`** (kebalikannya `0,738424`), terverifikasi konsisten pada seluruh 5 hari bursa pra-ex-date:
  - `2026-09-28`: IDX `1.355` / Yahoo `1.000,57` = `1,35423×`
  - `2026-09-29`: 15m `1.325` / Yahoo `978,41` = `1,35424×`
  - `2026-09-30`: IDX & 15m `1.350` / Yahoo `996,88` = `1,35423×`
  - `2026-10-01`: IDX & 15m `1.410` / Yahoo `1.041,18` = `1,35423×`
  - `2026-10-02`: IDX & 15m `1.440` / Yahoo `1.063,33` = `1,35424×`
- **Akar masalah data (Bug Yahoo Finance)**: `yfinance` `Ticker('ENRG.JK').actions` / `splits` **kosong untuk 2026** (tidak ada event split/HMETD tercatat; hanya split lama `2017-07-26` = `0,125`), tetapi Yahoo secara diam-diam menerapkan faktor `0,738424` **hanya pada 5 hari bursa menjelang ex-date (`2026-09-28` s/d `2026-10-02`)** pada kolom `Close` (baik `auto_adjust=False` maupun `auto_adjust=True`), sementara hari-hari `≤ 2026-09-25` tetap mentah (`1.325`). Karena sinkronisasi incremental harian `stock_prices`, `2026-09-28` (`1.355`) dan `2026-09-29` (`1.325`) sudah telanjur tersimpan mentah, lalu `2026-09-30` (`996,88`) masuk dalam skala disesuaikan → tercipta **jatuhan palsu `−24,76%` dalam 1 hari**. *(Catatan tambahan: pola serupa sempat terjadi 3 hari di `2026-08-11..13` saat rencana cum-date awal Agustus sebelum dijadwal ulang ke Oktober.)*

---

### 1.2 Apakah sinyal GABUNGAN ENRG 29 Sep / 30 Sep / 1 Okt asli atau artefak data?
**100% ARTEFAK DATA** — bukan hanya 3 sinyal itu, melainkan **seluruh 8 sinyal ENRG beruntun di `tracker.sqlite3` dari `trigger_date = 2026-09-28` hingga `2026-10-07` (`entry_date = 2026-09-29` s/d `2026-10-08`)** tidak satu pun yang menyala jika dihitung pada satu skala konsisten!

Perhitungan ulang `ret_2d` dan `dd_20d` pada skala konsisten (seluruh harga `≤ 2026-10-02` dari `idx_daily_summaries` dibagi `1,354235`, `≥ 2026-10-05` tetap harga riil pasca-ex-date):

| Tanggal Trigger | Close `stock_prices` | Close Mentah BEI | Close Skala Konsisten | `ret_2d` Konsisten | `dd_20d` Konsisten | Trigger Konsisten? | Tercatat di `tracker.sqlite3`? |
|---|---:|---:|---:|---:|---:|---|---|
| 2026-09-22 | 1.220,00 | 1.220 | 900,88 | **−6,51%** | −17,01% | **YA (`ret2d`)** | Ya (asli) |
| 2026-09-28 | 1.355,00 | 1.355 | 1.000,56 | +3,44% | −7,82% | **TIDAK** | Ya (`ganda` → entry 29 Sep, `#736`) — **ARTEFAK** |
| 2026-09-29 | 1.325,00 | 1.330 | 982,10 | +0,38% | −9,52% | **TIDAK** | Ya (`ganda` → entry 30 Sep, `#737`) — **ARTEFAK** |
| 2026-09-30 | 996,88 | 1.350 | 996,87 | −0,37% | −8,16% | **TIDAK** | Ya (`drawdown` → entry 1 Okt, `#738`) — **ARTEFAK** |
| 2026-10-01 | 1.041,18 | 1.410 | 1.041,18 | +6,02% | −4,08% | **TIDAK** | Ya (`drawdown` → entry 2 Okt, skipped) — **ARTEFAK** |
| 2026-10-02 | 1.063,33 | 1.440 | 1.063,33 | +6,67% | −2,04% | **TIDAK** | Ya (`drawdown` → entry 5 Okt, skipped) — **ARTEFAK** |
| 2026-10-05 | 1.030,00 | 1.030 | 1.030,00 | −1,07% | −5,11% | **TIDAK** | Ya (`drawdown` → entry 6 Okt, skipped) — **ARTEFAK** |
| 2026-10-06 | 1.080,00 | 1.075 | 1.075,00 | +1,10% | −0,63% | **TIDAK** | Ya (`drawdown` → entry 7 Okt, skipped) — **ARTEFAK** |
| 2026-10-07 | 1.060,00 | 1.060 | 1.060,00 | +2,91% | −1,68% | **TIDAK** | Ya (`drawdown` → entry 8 Okt, `#742`) — **ARTEFAK** |
| 2026-10-08 | 1.000,00 | 1.000 | 1.000,00 | **−6,98%** | −7,24% | **YA (`ret2d`)** | Ya (asli) |

- **Kenapa sinyal `2026-10-01` s/d `2026-10-07` ikut menjadi artefak?** Karena puncak 20 hari masih memuat harga mentah pra-28 Sep (`1.460` / `1.325`), sehingga `close = 1.060` terlihat `dd_20d = −27,4% ≤ −20%`, padahal pada skala konsisten drawdown-nya hanya `−1,68%`.

---

### 1.3 Ticker lain dengan masalah serupa (Audit seluruh 130 ticker, `2021-09-02` s/d `2026-11-30`)

Pemindaian menyeluruh pada `stock_prices` (`source='yahoo_history_incremental'`, `124.492` baris) menggunakan 3 detektor simultan:
1. Selisih `close` harian vs bar 15 menit terakhir (`intraday_prices`) > 10%;
2. Lompatan `|ret harian| ≥ 15%` tidak didukung 15m, atau `|ret| > 35,5%` (melampaui batas ARA/ARB BEI), atau cocok rasio split klasik (`±3%`);
3. Harga desimal (`close <> FLOOR(close)`) berjendela pendek (`≤ 20` hari — ciri khas bug penyesuaian parsial HMETD Yahoo Finance).

| Ticker | Universe | Tanggal Lompatan | Harga Sebelum → Sesudah | Ret Harian | Bukti 15m / BEI | Dugaan Aksi Korporasi | Masuk Periode R1-B (2021–2025)? |
|---|---|---|---|---:|---|---|---|
| **ENRG** | **U1** | `2026-09-30` (+ `2026-08-11..13`) | `1.325 → 996,88` | −24,76% | 15m & IDX `1.350` (`1,3542×`) | HMETD IV Rp4,12T (ex `2026-10-05`) | Kalibrasi Agu–Nov 2026 |
| **VKTR** | U2 | `2026-10-02` | `825 → 672,87` | −18,44% | 15m & IDX `835` (`1,2410×`) | HMETD (ex `2026-10-07`) | Tidak (2026) |
| **INET** | **U1** | `2025-12-29` | `750 → 454,43` | −39,41% | Desimal 3 hari (`29 Des–2 Jan`) | HMETD (ex `2026-01-05`) | Tidak (> 28 Nov 2025) |
| **BNBR** | U2 | `2023-02-16` | `3.800 → 71,00` | −98,13% | 363 baris beku `vol=0` | Data stale Yahoo pra-resume | **YA (2021–2025 U2)** |
| **BNBR** | U2 | `2026-05-18` | `175 → 111,68` | −36,18% | Desimal `18–20 Mei` | HMETD (ex `2026-05-21`) | Tidak (2026) |
| **MINA** | U2 | `2025-06-30` | `80 → 66,25` | −17,19% | Desimal `30 Jun–8 Jul` (`1,2378×`) | HMETD (ex `2025-07-09`) | **YA (2021–2025 U2)** |
| **COCO** | U2 | `2025-09-30` | `500 → 158,69` | −68,26% | Desimal `30 Sep–8 Okt` (`2,7097×`) | HMETD #1 (ex `2025-10-09`) | **YA (2021–2025 U2)** |
| **COCO** | U2 | `2026-06-29` | `170 → 83,19` | −51,06% | IDX raw `145` (`1,7430×`) | HMETD #2 (ex `2026-07-09`) | Tidak (2026) |
| **SINI** | U2 | `2026-06-29` | `9.375 → 6.234,25` | −33,50% | IDX raw `9.250` (`1,4837×`) | HMETD (ex `2026-07-08`) | Tidak (2026) |
| **PACK** | U2 | `2026-01-12` | `3.280 → 272,00` | −91,71% | Lompatan `12,06×` | Aksi korporasi (ex `2026-01-12`) | Tidak (2026) |

*Catatan non-anomali yang diperiksa dan dipastikan BUKAN bug skala*:
- `INET` `2023-12-14` (`142 → 93`, `−34,51%`) dan `BRRC` `2025-01-16..17` (`168 → 110 → 75`): harga bilangan bulat, murni ARB harian saham papan harga < Rp200.
- `INCO` (`2024-06-10`, `−4,29%`), `BUVA` (`2025-11-03`, `−11,50%`), `PADI` (`2026-05-18`, `−11,01%`), `PSSI` (`2026-10-19`, `−9,96%`): penyesuaian dividen/HMETD kecil di bawah ambang `|ret| ≥ 15%`.
- Ticker U1 selain `ENRG` & `INET` (`BUMI, DEWA, BRPT, SMGR, ESSA, UNVR, PTRO, RAJA, PSAB`): **bersih** (tidak ada lompatan skala parsial di `2021–2026`).

---

### 1.4 Apakah ada trade forward lain yang terdampak?
Pemeriksaan seluruh trade forward (`is_real = 0`, non-`SIMULASI`) pada seluruh ticker di tabel atas:
1. **`ENRG` `#736` (`29 Sep`), `#737` (`30 Sep`), `#738` (`1 Okt`)**: sudah ditandai `honest_method = 'price_scale_mismatch'` di Tahap B, dan kini terbukti pemicu sinyalnya pun artefak data.
2. **`ENRG` `#742` (`entry_date = 2026-10-08`, entry `Rp995`, exit `SL -3,52%` lama / `-4,02%` kotor jujur)**: harga entry & exit 15m-nya berada di skala yang sama (pasca-ex-date), sehingga lolos guard skala Tahap B (`honest_method = 'exit_engine_v1_15m'`), **namun sinyal pemicu `drawdown` pada `2026-10-07` terbukti artefak jendela 20 hari** (membandingkan `1.060` pasca-ex-date terhadap puncak `1.460` pra-ex-date). Sesuai larangan §2.4, **`honest_*` dan baris `#742` di DB TIDAK diubah** — cukup dilaporkan ke user dan dikeluarkan di kalibrasi R1-B (Tahap 3).
3. **Ticker lain (`VKTR`, `INET`, `BNBR`, `COCO`, `PACK`, `SINI`)**: **TIDAK ADA** trade forward lain yang terdampak (`PACK #879` entry `2026-11-11`, berjarak 10 bulan setelah lompatan Jan 2026; `INET` seluruh trade forward mulai Agu 2026, berjarak 7 bulan setelah HMETD Des 2025; `VKTR`/`BNBR`/`COCO`/`SINI` tidak punya trade forward di `trades`).

---

## 2. Daftar Penyesuaian Wajib untuk Tahap 3 (`quant/research_r1/price_adjustments.json`)

Semua penyesuaian hanya diterapkan di salinan cache riset `load_data.py` (DB tidak diubah):

| Ticker | Aksi (`direction`) | Tanggal Batas | Faktor | Alasan Singkat |
|---|---|---|---:|---|
| `BNBR` | `drop_before` | `< 2023-02-16` | `1,0` | Buang 363 baris beku (`3.800`, `vol=0`) sebelum perdagangan aktif |
| `MINA` | `divide_before` | `< 2025-06-30` | `1,2378` | HMETD Jul 2025 (masuk U2 2021–2025) |
| `COCO` | `divide_before` | `< 2025-09-30` | `2,709733` | HMETD #1 Okt 2025 (masuk U2 2021–2025) |
| `INET` | `divide_before` | `< 2025-12-29` | `1,6285` | HMETD Jan 2026 (di luar 2021–2025) |
| `PACK` | `divide_before` | `< 2026-01-12` | `12,0588` | Aksi korporasi Jan 2026 (di luar 2021–2025) |
| `BNBR` | `divide_before` | `< 2026-05-18` | `1,5670` | HMETD Mei 2026 (di luar 2021–2025) |
| `COCO` | `divide_before` | `< 2026-06-29` | `1,7430` | HMETD #2 Jul 2026 (di luar 2021–2025) |
| `SINI` | `divide_before` | `< 2026-06-29` | `1,4837` | HMETD Jul 2026 (di luar 2021–2025) |
| `ENRG` | `multiply_range` | `2026-08-11..13` | `1,3360` | Kembalikan 3 hari penyesuaian prematur Agu 2026 sebelum faktor Sep |
| `ENRG` | `divide_before` | `< 2026-09-30` | `1,354235` | HMETD IV Okt 2026 (masuk kalibrasi Agu–Nov 2026) |
| `VKTR` | `divide_before` | `< 2026-10-02` | `1,2410` | HMETD Okt 2026 (di luar 2021–2025) |

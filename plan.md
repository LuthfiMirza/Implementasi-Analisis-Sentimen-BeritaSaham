# Plan Eksekusi & Audit Sentimena — Active Plan

Dibuat: 2026-07-19 | Diperbarui & Dirampingkan: 2026-09-21  
Dokumen ini mencatat fase aktif yang sedang dikerjakan pada sistem Sentimena.

---

## 🗄️ Peta Arsip Jejak Audit (Riwayat Lengkap Terarsip Rapi)

Untuk menjaga performa repositori agar tetap ringan dan cepat, riwayat fase sebelumnya yang telah selesai telah diarsipkan secara utuh tanpa ada satu kata pun yang dihapus:

| Era / Topik | Lokasi Berkas Arsip | Cakupan Fase | Keterangan |
| :--- | :--- | :---: | :--- |
| **Era 1: Riset Skripsi & ML Sentimen** | [`docs/audit_history/plan_era1_skripsi_ml.md`](docs/audit_history/plan_era1_skripsi_ml.md) | **Fase 0 s/d Fase Z** <br>*(1.603 baris)* | Fine-tuning IndoBERT, evaluasi model V6A/V6B, fix RSS feed berita, dataset skripsi. |
| **Era 2: Live Trading Tracker & Sinyal**| [`docs/audit_history/plan_era2_live_trading_tracker.md`](docs/audit_history/plan_era2_live_trading_tracker.md) | **Fase AA s/d Fase EX** <br>*(5.366 baris)* | Peluncuran live tracker BUMI/DEWA/BRPT/INET, trailing stop 15-menit, bot Telegram, reconciler. |
| **Manual Strategi TINS Bottom-to-Top** | [`quant/drawdown_bounce_tracker/TINS_BOTTOM_TO_TOP_NOTES.md`](quant/drawdown_bounce_tracker/TINS_BOTTOM_TO_TOP_NOTES.md) | **Source of Truth** | Aturan baku buy, sell, risk management 3%, dan tabel 12 trade TINS. |
| **Manual Strategi Self-Radar V1** | [`quant/drawdown_bounce_tracker/SELF_RADAR_V1_NOTES.md`](quant/drawdown_bounce_tracker/SELF_RADAR_V1_NOTES.md) | **Source of Truth** | Aturan overnight scalp radar jam 15:35 WIB. |
| **Laporan Riset TINS Terverifikasi** | [`output/tins_bottom_to_top_strategy_report.md`](output/tins_bottom_to_top_strategy_report.md) | **Audit Report** | Laporan resmi komparasi 6 model trading TINS. |

---

## 🚀 Fase Aktif Terkini

### Fase EY — Riset Strategi TINS Bottom-to-Top & Mitigasi Risiko Maksimal 3% (21 Sep 2026)

#### 1. Latar Belakang Masalah
* Pengujian awal strategi bawaan *Drawdown-Bounce* dan *Bottom Rebound* kaku pada saham **TINS** (periode 1 Des 2025 s/d 21 Sep 2026) menghasilkan kerugian **-5.8% s/d -14.6%**.
* Keluhan User:
  1. Patokan kaku 10 hari bursa membuat posisi yang tadinya cuan berbalik menjadi rugi.
  2. Adanya dua trade yang minus $\ge 5\%$ (Trade 17 Mar -5.62% dan Trade 11 Mei -5.01%).
  3. Permintaan: Cari pola di mana harga terbawah (ambil) dan jual saat di atas, serta batasi risiko maksimal di 2% - 3%.

#### 2. Investigasi & Solusi Kuantitatif
1. **Pelepasan Batas 10 Hari Bursa pada Momentum:**
   * Begitu batas kaku 10 hari diganti dengan Trailing Stop fleksibel 5.0%, performa strategi Momentum naik drastis menjadi **Win Rate 85.7%** dan modal Rp 10 Juta tumbuh menjadi **Rp 14.448.024 (+44.48%)**.
2. **Data Mining Siklus Ayunan TINS (41 Bottom & 40 Peak):**
   * *Bottom Signature:* Stochastic %K $< 30$ / BB %B $< 0.25$ + Konfirmasi Lilin Hijau (`Close > Open` & `Close > Close[-1]`). Membalikkan tren turun menjadi reli rata-rata +25%.
   * *Peak Signature:* Stochastic %K $> 75$ / BB %B $> 0.85$ + Kemunduran 2.5% dari puncak tertinggi (*Peak Price*).
3. **Penjinakan Risiko Minus $\ge 5\%$:**
   * Trade 17 Maret (-5.62%) disebabkan karena menunggu sore hari jam 16:00 Close. Dengan **Auto-Cut Broker 3.0% Intraday**, kerugian langsung terpotong menjadi **-3.80% net** (-3.0% murni).
   * Trade 11 Mei (-5.01%) sebenarnya sempat naik +3.93% di hari ke-2 & ke-3. Dengan **Trailing Profit Lock 2.5% dari Puncak**, posisi tidak dibiarkan berbalik rugi.

#### 3. Hasil Validasi Akhir (Modal Rp 10.000.000)
* **Total Trade:** 12 Trade (8 Win, 4 Loss).
* **Win Rate:** **66.7%**.
* **Kerugian Maksimal:** **-3.80% net** (Rugi harga saham murni 3.00% + fee 0.80%). **Sama sekali tidak ada trade yang minus 5%**.
* **Hasil Akhir Modal:** **Rp 18.466.070 (+84.66% | Profit Bersih: Rp 8.466.070)**.
* Script verifikasi reproducible: `quant/test_optimized_risk_be.py`.

#### 4. Status Fase EY: SELESAI (21 Sep 2026).
Dokumentasi operasional disimpan di `quant/drawdown_bounce_tracker/TINS_BOTTOM_TO_TOP_NOTES.md`. Laporan formal di `output/tins_bottom_to_top_strategy_report.md`. Riwayat audit lama sukses dipisahkan ke `docs/audit_history/`.

---

### Fase EZ — Otomatisasi Strategi TINS Bottom-to-Top ke Signal Radar & Telegram Alert (21 Sep 2026)

#### 1. Latar Belakang & Kebutuhan
* Pengguna menyetujui penerapan otomatisasi penuh (Opsi 1) dari temuan riset Fase EY agar TINS dimonitoring secara real-time via Signal Radar web dan dikirim otomatis ke Telegram saat sinyal beli/jual muncul.
* TINS dilepaskan dari aturan generic GABUNGAN/BOTTOM_REBOUND agar tidak terjebak dalam batas 10-hari bursa yang kaku.

#### 2. Implementasi Sistem Kuantitatif
1. **Database Schema (`quant/drawdown_bounce_tracker/schema.sql`):**
   * Membuat tabel `tins_bottom_to_top_signals` dengan audit trail append-only (`tins_btt_no_update`, `tins_btt_no_delete`).
2. **EOD Signal Detector (`detect_signal.py`):**
   * Fungsi `detect_tins_bottom_to_top()`: scanning EOD 15:18 WIB untuk kondisi dasar diskon (Stoch %K < 30 / BB %B < 0.25 / RSI < 45) + konfirmasi lilin hijau.
   * Format alert Telegram kaya informasi: status sinyal, indikator, harga beli, rekomendasi Stop Loss (-3%), target trailing cuan 2.5%, dan auto-register ke `open_positions.json` (strategy: `BOTTOM_TO_TOP`).
3. **Intraday Monitor & Alerting (`check_trailing_stop.py`):**
   * Hard Stop Loss alert (-3.0% harga saham) untuk mencegah kerugian $\ge 5\%$.
   * Trailing Profit Lock alert (kemunduran 2.5% dari puncak tertinggi setelah profit $\ge +3.0\%$).
4. **Backend Signal Radar (`SignalRadarService.php`):**
   * Menambahkan `buildTinsBottomToTopRow()`: live calculation Stochastic %K 14-period, Bollinger Band %B 20-period, RSI14 Wilder, dan status 4-tingkat (`BUY SEKARANG`, `DISKON SIKLUS`, `OVERBOUGHT`, `WAIT`).
5. **Frontend Signal Radar (`radar.blade.php` & `app.js`):**
   * Menampilkan kartu khusus TINS Bottom-to-Top Swing dengan badge live status, harga live, konfirmasi lilin hijau, level SL ketat Rp, dan metrik teknikal.
6. **Automated Testing (`tests/Feature/SignalRadarTest.php`):**
   * Menambahkan unit test deteksi kondisi diskon + lilin hijau (`test_tins_bottom_to_top_trigger_detected_on_oversold_and_green`) dan kondisi overbought (`test_tins_bottom_to_top_not_triggered_when_overbought`). 9 test lolos (47 assertions).

#### 3. Status Fase EZ: SELESAI (Aktif Produksi).
Sinyal otomatis aktif di cron EOD 15:18 WIB dan intraday trailing monitor setiap 15 menit. Live radar dapat dipantau di halaman `/trades/radar`.

---

### Fase FA — Otomatisasi 2-Tahap BSJP Momentum: Early Warning 15:00 WIB & Konfirmasi 15:35 WIB (21 Sep 2026)

#### 1. Latar Belakang & Validasi Kuantitatif
* Reverse engineering dari 20 saham screener Stockbit (SMLE, BKDP, VERN, PSDN, GRIA, ASLC, RISE, DSFI, MAYA, BAIK, SCNP, IOTF, MSIE, CARS, ARII, NATO, AMIN, BCIC, URBN, VINS) menghasilkan 5 aturan inti:
  1. *Volume Spike:* Volume > Previous Volume (1.5x s/d 50x).
  2. *Bullish Candle:* Price > Open Price.
  3. *Price Return:* Kenaikan $\ge +3.0\%$.
  4. *Liquidity:* Nilai transaksi $\ge \text{Rp 100 Juta}$.
  5. *Breakout:* Price $\ge$ Price MA5 atau MA10.
* Backtest historis membuktikan:
  * Model Swing Hold 1 Hari: Modal Rp 10 Juta anjlok menjadi **Rp 3.605.542 (-63.94%)** (rugi dibanting bandar pada sore H+1).
  * Model BSJP Murni (Beli Sore Jual Open 09:00 WIB): Modal Rp 10 Juta melonjak menjadi **Rp 55.382.991 (+453.83% | WR 50.0%)**!
  * Probabilitas H+1 Pagi mencetak *Higher High*: **82.8%** dengan rata-rata puncak **+6.38%**.

#### 2. Solusi Data Akurat & Skema 2-Tahap
* **Tantangan Waktu:** User menginginkan screening dimulai sejak **Pukul 15:00 WIB** agar punya waktu 35 menit untuk menganalisis order book dengan santai sebelum penutupan.
* **Skema 2-Tahap:**
  1. **Pukul 15:00 WIB (Early Warning):** Scan lonjakan volume & lilin hijau awal. Kirim alert Telegram untuk mulai pantau 3-5 saham terkuat.
  2. **Pukul 15:35 WIB (Final Confirmation):** Validasi ulang apakah candle tetap hijau solid tanpa guyuran menit akhir. Kirim rekomendasi beli di Pre-Closing (15:50 WIB).
  3. **Pukul 08:52 WIB (Morning Reminder):** Pengingat 8 menit sebelum bursa buka untuk memasang antrian jual di pembukaan 09:00 WIB (Target TP +2.5% / Open).

#### 3. Implementasi Sistem
1. **Artisan Command (`app/Console/Commands/ScanBsjpMomentumCommand.php`):**
   * Perintah `trade:scan-bsjp {--stage=early|confirm|reminder} {--send}`.
   * Query database BEI `idx_daily_summaries` secara instan (kecepatan 7 ms).
   * Notifikasi Telegram otomatis berformat HTML lengkap dengan target TP (+2.5%) dan SL (-3.0%).
2. **Scheduler Cron (`routes/console.php`):**
   * 15:00 WIB (Senin-Jumat): `trade:scan-bsjp --stage=early --send`
   * 15:35 WIB (Senin-Jumat): `trade:scan-bsjp --stage=confirm --send`
   * 08:52 WIB (Senin-Jumat): `trade:scan-bsjp --stage=reminder --send`
3. **Web Signal Radar (`SignalRadarService.php` & `radar.blade.php`):**
   * Method `buildBsjpMomentumRows()` menambahkan kandidat BSJP real-time ke payload JSON `/trades/radar-data`.
   * Komponen UI responsif menampilkan kartu saham dengan badge status tahap, harga sore, nilai transaksi, rasio volume, dan instruksi entry/exit.
4. **Pengujian & Verifikasi:**
   * Unit test `test_bsjp_momentum_section_present_in_radar_data` lolos (10/10 tests, 53 assertions).
   * Verifikasi browser visual via subagent: tangkapan layar `bsjp_momentum_section_1790006227203.png` memvalidasi rendering sempurna kartu BSJP.
   * Uji coba kirim live alert Telegram sukses diterima di chat ID `7162558029` dan `8870402966`.

#### 4. Status Fase FA: SELESAI (Aktif Produksi).
Sistem scanner 2-tahap telah aktif di cron scheduler dan terintegrasi penuh di halaman `/trades/radar`.

---

### Fase FB — Klasifikasi Top Gainers Mover (Super Rocket vs Sweetspot) & Filter Kategori Web Radar (21 Sep 2026)

#### 1. Latar Belakang & Analisis 50 Top Gainers
* Pengguna menguji 50 saham *Top Gainers / Movers* bursa (CSMI, TRUE, BBSS, JAWA, AGAR, NASI, HOPE, BAJA, INTD, GDST, COIN, CHEM, TRIN, WAPO, PRAY, AISA, HELI, SQMI, IBOS, FLMC, IRSX, DPUM, GTSI, MAYA, PKPK, HUMI, GRIA, TCPI, BIPI, MSIE, PSDN, BKDP, NATO, ARII, RELI, RISE, VERN, NEST, CENT, KKES, SMLE, GWSA, SCNP, UVCR, AMIN, WIIM, SILO, BAIK, FOLK, VINS).
* Pertanyaan Kritis: Mengapa saham-saham ini terbang, apakah semuanya bagus untuk BSJP, dan bagaimana membedakan calon ARA vs saham likuid serta menolak jebakan fakeout?
* Temuan Kuantitatif:
  1. **🚀 Super Rocket ($\ge$ 15% / Calon ARA):** Lonjakan volume 14x s/d 53x lipat (`BBSS` 53.2x, `CSMI` 18.3x). Potensi gap-up pagi rata-rata **+8.82%**, tetapi antrian offer rawan terkunci ARA saat pre-closing.
  2. **🎯 Sweetspot BSJP (4% - 15% / Likuiditas Terbuka):** Saham seperti `COIN`, `CHEM`, `SQMI`, `IRSX`, `GRIA`, `PSDN`, `SMLE`, `SCNP`. Antrian offer melimpah di pre-closing 15:50 WIB sehingga order beli 100% pasti match, dengan **Win Rate pagi 83.9%** (rata-rata kenaikan +4.30%).
  3. **⛔ Jebakan Batman / Volume Trap:** Saham yang naik tinggi tanpa volume (`NASI` +24.79% tapi volume ratio hanya 0.18x / drop 82%, `WAPO` 0.56x, `DPUM` 0.49x, `RELI` trx cuma Rp 51 Juta). Wajib disaring oleh kriteria volume spike $\ge 1.5x$ dan nilai transaksi $\ge$ Rp 1 Miliar.

#### 2. Implementasi Sistem
1. **Artisan Command & Engine CLI:**
   * Ditambahkan opsi `--category=all|sweetspot|rocket` pada `php artisan trade:scan-bsjp` dan `quant/screen_bsjp_live.py`.
   * Labeling otomatis badge `[🚀 Super Rocket]` dan `[🎯 Sweetspot]` pada tabel CLI dan pesan alert Telegram.
2. **Web Signal Radar UI (`radar.blade.php` & `app.js`):**
   * Filter tabs reaktif Alpine.js: `Semua`, `🚀 Super Rocket (≥15%)`, dan `🎯 Sweetspot BSJP (4% - 15%)`.
   * Badge kategori berwarna cerah pada setiap kartu emiten (`bg-rose-500` vs `bg-emerald-500`).
3. **Pengujian Kuantitatif & Database SQLite/MySQL:**
   * Query volume spike distandarisasi ke klausa `WHERE t.volume >= p.volume * 1.5` untuk kompatibilitas penuh SQLite dan MySQL.
   * Isolasi cache test menggunakan array store di lingkungan pengujian.
   * Seluruh 10 test di `SignalRadarTest` lulus 100% (60 assertions).

#### 3. Status Fase FB: SELESAI (Aktif Produksi).
Fitur klasifikasi kategori BSJP dan filter tabs telah aktif di `/trades/radar` dan bot Telegram. Riwayat commit dicatat secara atomik ke repositori utama.

---

### Fase FC — BSJP Live Trade Tracker, Alokasi Modal Rp 20.000.000, & Evaluator Otomatis 09:05 WIB (22 Sep 2026)

#### 1. Latar Belakang & Kebutuhan Pengguna
* Setelah pengujian backtest BSJP murni (144 trade menghasilkan pertumbuhan modal **+453.83%** dari Rp 10 Juta menjadi Rp 55,38 Juta), pengguna meminta sistem pencatatan nyata (**Live Trade Tracker**) untuk mulai trading asli.
* Parameter eksekusi baku yang ditentukan:
  1. **Alokasi Modal:** **Rp 20.000.000** per saham (menghitung jumlah lot otomatis sesuai harga emiten dan fee beli).
  2. **Struktur Fee Broker:** Fee beli **0.15%**, Fee jual **0.25%** (total round-trip 0.40%).
  3. **Filter Likuiditas Ketat:** Transaksi harian minimal $\ge$ **Rp 5 Miliar s/d Rp 10 Miliar+** (contoh: `BIPI` Rp 115,5M, `IRSX` Rp 73,3M, `DYAN` Rp 18,7M, `HUMI` Rp 14,6M, `CENT` Rp 8,5M, `SMLE` Rp 7,8M, `PSDN` Rp 6,1M, `BSSR` Rp 30,5M) agar eksekusi order modal Rp 20 Jt (200 - 2.000 lot) langsung match tanpa risiko slippage.
  4. **Protokol Waktu:** Entry pre-closing 15:50 WIB &rarr; Hold menginap &rarr; Exit di pembukaan bursa 09:00 WIB (Target TP +2.5% / SL -3.0%).

#### 2. Implementasi Arsitektur Sistem
1. **Database Migration (`database/migrations/2026_09_22_100000_create_bsjp_trade_logs_table.php`):**
   * Membuat tabel `bsjp_trade_logs` untuk mencatat detail signal, tanggal entry/exit, harga masuk/keluar, alokasi modal Rp 20 Jt, lot riil, status (`PENDING`, `OPEN`, `CLOSED`, `SKIPPED`), tipe exit (`OPEN_MARKET`, `TARGET_TP`, `STOP_LOSS`, `MANUAL`), serta kalkulasi PnL kotor dan bersih.
2. **Model Eloquent (`app/Models/BsjpTradeLog.php`):**
   * Menambahkan fungsi presisi `calculateLots($capital, $price, $buyFeeRate)` dan `calculatePnl($entryPrice, $exitPrice, $lots, $buyFeeRate, $sellFeeRate)`.
   * Method `closeTrade($exitPrice, $exitedAt, $notes, $exitType)` untuk penutupan posisi otomatis / manual.
3. **Controller & Web Routing (`BsjpTradeController.php` & `routes/web.php`):**
   * Endpoint `GET /trades/bsjp-tracker`: Dasbor analitik portofolio BSJP (Metrik Modal Awal Rp 20 Jt, Total Realized PnL, Win Rate, Posisi Terbuka Menginap, dan Riwayat Trade).
   * Endpoint `POST /trades/bsjp-tracker/buy`: Form eksekusi beli sore pre-closing.
   * Endpoint `POST /trades/bsjp-tracker/{log}/sell`: Form eksekusi jual di open pagi atau saat TP tercapai.
   * Endpoint `POST /trades/bsjp-tracker/{log}/skip`: Menandai sinyal dilewati jika volume offer tidak memadai.
4. **Tampilan Web UI Modern (`resources/views/trades/bsjp_tracker.blade.php`):**
   * Tampilan Glassmorphism Dark Mode Sentimena dengan 4 KPI metric cards, tabel posisi aktif menginap lengkap dengan kalkulasi target TP/SL, tabel riwayat trading selesai, dan modal dialog Alpine.js.
   * Navigasi global sidebar di `resources/views/layouts/app.blade.php` dan tombol 1-klik `[🛒 Catat Beli Rp 20 Jt]` di kartu emiten `resources/views/trades/radar.blade.php`.
5. **Registrasi Emiten Likuid & Sinkronisasi Harga:**
   * Mendaftarkan 20 emiten likuid baru (`CENT`, `PSDN`, `SMLE`, `IRSX`, `HUMI`, `BIPI`, `CBRE`, `BKDP`, `DSFI`, `DYAN`, `BSSR`, `CSMI`, `ASLI`, `SRSN`, `DOOH`, `SMIL`, `AGAR`, `IDEA`, `IKAN`, `PSSI`) ke database `stocks` (`is_active = 1`) dan watchlist pengguna.
   * Sinkronisasi data harga real-time via `stocks:sync-live`.
6. **Evaluator Otomatis Pukul 09:05 WIB (`EvaluateBsjpTradesCommand.php` & `routes/console.php`):**
   * Command `php artisan trade:evaluate-bsjp` otomatis dijalankan setiap hari bursa jam 09:05 WIB untuk memeriksa posisi menginap terhadap harga open bursa.
7. **Pengujian Fitur Otomatis (`tests/Feature/BsjpTradeTrackerTest.php`):**
   * 5 test suite lengkap (render halaman, buy calculation lot Rp 20 Jt, sell PnL calculation fee broker, skip action, artisan command execution) lulus 100% (15 assertions).

#### 3. Status Fase FC: SELESAI (Aktif Produksi).
Sistem pencatatan trade live BSJP aktif penuh dan siap digunakan pengguna untuk eksekusi portofolio riil Rp 20.000.000.

---

### Fase FD — Riset Forensik 591 Trades, Signal Quality Grader (`A+/A/B/C`), & Dashboard Evaluasi Pola (14 Nov 2026)

#### 1. Latar Belakang & Temuan Kuantitatif (`587 Closed Trades` + `4 Open Trades`)
* Audit menyeluruh terhadap 587 posisi tertutup di `/trades` (`2025-12-05` s/d `2026-11-13`, Win Rate Global **64,91%**, Profit Factor **4,66**, Total Profit **+Rp 274.895.328**) mengungkap 5 pola kunci pembeda antara *Winning Trades* (381) dan *Losing Trades* (206):
  1. **Efektivitas Trailing Stop 2,0%:** Posisi yang berhasil mencapai Trailing Stop memiliki **Win Rate 96,49%** (`110 W / 4 L`, Avg PnL **+6,55%**). Seluruh kerugian berasal dari kegagalan pantulan di Hari ke-1/ke-2 (`stop_loss`) atau *tail loss* lama (`> -3,5%`).
  2. **Ledakan Volume Institusi (`Vol / Vol_MA20`):** Entri saat volume meledak **`> 1,3x MA20`** menghasilkan **Win Rate 75,36%** (`104 W / 34 L`, **PF 8,26**), jauh mengungguli volume kering `< 0,7x MA20` (**WR 59,51%**).
  3. **Skenario A vs Skenario B (`Lower Wick %`):** Entri dengan serapan bid sore (**`Lower Wick 1,0% – 2,5%`**, Skenario A) mencetak **Win Rate 71,56%** (**PF 5,79**), sedangkan *Dead Low / ARB* (`< 0,5%`, Skenario B) turun ke **59,00%**.
  4. **Kurva "U" pada RSI-14:** Zona Emas berada di **`RSI <= 40`** (**WR 67,19%**, PF **5,26**, profit **+Rp 101,48 Juta**) dan **`RSI >= 55`** (**WR 72,13%**, PF **10,61**). Sebaliknya, **Zona Tanggung (`RSI 40 – 55`)** menjebak **36,4% dari seluruh kekalahan** (**WR 60,11%**, PF **3,13**).
  5. **Celah Data di Tabel `trades`:** Kolom `indicators_snapshot`, `dss_score`, dan `sentiment_avg` pada 587 trade masih kosong (`NULL`), sehingga halaman `/trades` belum bisa menampilkan skor kualitas sinyal dan analitik pola otomatis.

#### 2. Rencana Eksekusi 4 Tahap (Fase FD-1 s/d FD-4)
1. **Tahap FD-1 (`trades:backfill-indicators`):**
   * Membuat command Artisan untuk menghitung & mengisi `indicators_snapshot` (`rsi_14`, `lower_wick_pct`, `vol_ratio_ma20`, `ret_1d`, `ret_2d`, `dd_20d`, `ihsg_ret_1d`, `ihsg_above_ma20`, `sub_signal`, `wick_scenario`, `quality_score`), `signal_quality` (`A+`, `A`, `B`, `C`), dan `sentiment_avg` pada seluruh **591 trade** di database.
2. **Tahap FD-2 (Auto-Feature Logger & Guard Skenario B di Scanner & Sync):**
   * Memperbarui `detect_signal.py`, `CheckTelegramCommandsCommand.php`, dan `CheckTrailingStopAlertCommand.php` agar setiap posisi baru maupun posisi yang ditutup otomatis menyimpan telemetri indikator + *MFE/MAE* (`peak_price`, `pullback_pct`) serta memblokir emiten *PF < 1,0* (`PSAB`, `TLKM`).
3. **Tahap FD-3 (Upgrade UI `/trades` & `/trades/laporan`):**
   * Menambahkan kartu & tabel **Evaluasi Pola & Grade Kualitas Sinyal (`A+`, `A`, `B`, `C`)**, performa per **Zona RSI**, **Volume Ratio**, dan **Lower Wick** di `/trades/laporan`, serta menambahkan `bottom_to_top` ke ringkasan strategi.
4. **Tahap FD-4 (Verifikasi & Pengujian Otomatis):**
   * Menjalankan backfill pada 591 trade dan memvalidasi seluruh fitur lewat PHPUnit.

#### 3. Status Fase FD: SELESAI (Aktif Produksi).
Seluruh 591 trade telah terisi telemetri indikator & Grade Kualitas. Filter blacklist PSAB/TLKM aktif di scanner dan dashboard evaluasi pola live di `/trades/laporan`.

---

### Fase FE — Live Signal Quality Radar, Visualisasi Ekskursi MFE/MAE, & Watchdog Stabilitas Sistem (15 Nov 2026)

#### 1. Latar Belakang & Kebutuhan Pengguna
* Pengguna menyetujui eksekusi gabungan **Opsi 2** (Integrasi Live Quality Grader di `/trades/radar`), **Opsi 3** (Visualisasi MFE/MAE & Riset Trailing Stop di `/trades/laporan`), serta fondasi **Stabilitas Sistem** (Watchdog Auto-Healing & Endpoint Healthcheck) untuk memastikan platform berjalan stabil 24/7 dan trading terarah secara saintifik.

#### 2. Implementasi Sistem 5 Tahap (FE-1 s/d FE-5)
1. **Tahap FE-1: Fondasi Stabilitas & Healthcheck Mandiri:**
   * Dibuat script `watchdog_sentimena.sh` di root direktori untuk menginspeksi ketersediaan MySQL, Sentiment API (8002), Prediction API (8001), Web Server (8000), dan Scheduler cron. Mampu melakukan auto-revive otomatis jika servis terhenti.
   * Dibuat controller `app/Http/Controllers/HealthController.php` dan endpoint publik `GET /health` yang merespons status kesehatan 5 servis secara transparan.
   * Ditambahkan visual pill `Sistem: Aktif` pada topbar `resources/views/layouts/app.blade.php`.
   * Unit test `tests/Feature/HealthCheckTest.php` lulus 100% (20 assertions).
2. **Tahap FE-2: Integrasi Live Quality Grader di `/trades/radar` (Opsi 2):**
   * Diperbarui `SignalRadarService.php` dengan dependency injection `TradeQualityGraderService`.
   * Setiap kandidat pada strategi `GABUNGAN`, `MOMENTUM`, `BOTTOM_REBOUND`, `SELF_RADAR_V1`, `TINS_BOTTOM_TO_TOP`, dan `BSJP_MOMENTUM` kini memiliki atribut `quality` (`grade`, `score`, `status`, `recommended_sizing_pct`, `action_advice`, dan checklist 5 faktor).
   * Ditambahkan Filter Bar Interaktif pada `resources/views/trades/radar.blade.php` dan `resources/js/app.js`: `Semua`, `🌟 Grade A+ (100% Porsi)`, `✅ Grade A (Standar)`, `⚠️ Grade B (50% Porsi)`, `⛔ Grade C (Tunda/Day-2)`.
   * Kartu kandidat dilengkapi Badge Grade cerah, indikator chip RSI/Vol/Wick, dan kotak rekomendasi aksi pre-closing 15:50 WIB.
   * Unit test `tests/Feature/SignalRadarTest.php` dan `tests/Feature/SignalRadarQualityTest.php` lulus 100% (73 assertions).
3. **Tahap FE-3: Riset Kuantitatif & Simulasi Trailing Stop MFE/MAE (Opsi 3 Backend):**
   * Dibuat script riset kuantitatif `quant/drawdown_bounce_tracker/research_mfe_trailing.py` mengevaluasi 587 transaksi tertutup di database.
   * Temuan empiris: Rata-rata puncak cuan (MFE) global mencapai **+6,63%** (Winning Trades: **+10,15%**, Losing Trades: **+0,13%**). Efisiensi penguncian cuan (*Capture Ratio*) via Trailing Stop mencapai **65,8%** dari puncak tertinggi.
   * Simulasi 5 parameter: Trailing Stop **2,0%** terbukti sebagai *Golden Baseline* (PF 4,16), sementara Tier S (`SMGR`/`BRPT`) optimal di **1,8%** (PF 5,48) dan Tier A (`BUMI`/`DEWA`/`ENRG`) mentoleransi hingga **2,5%** (PF 4,12).
   * Laporan formal disimpan di `reports/mfe_trailing_stop_research_20261115.md` dan cache JSON di `storage/app/mfe_analytics_cache.json`.
   * Method `buildMfeExcursionAnalytics()` ditambahkan ke `TradeQualityGraderService.php`.
4. **Tahap FE-4: Visualisasi Scatter MFE & Evaluasi Trailing di `/trades/laporan` (Opsi 3 Frontend):**
   * Diperbarui `TradeController::laporan()` menyalurkan payload `$mfeAnalytics`.
   * Ditambahkan seksi interaktif pada `resources/views/trades/laporan.blade.php`:
     - 4 KPI Card (Rata-Rata Puncak MFE, Efisiensi Kunci Cuan, MFE Losing Trades, Optimal Trailing Baseline).
     - Grafik interaktif **Scatter Plot (Chart.js)**: memetakan Puncak Cuan MFE (%) vs Realisasi Exit PnL (%), membedakan titik winning exit vs stop loss.
     - Tabel Komparasi Simulasi Trailing (1,5% s/d 3,0%) & Tabel Rekomendasi per Kluster Emiten (Tier S, A, B).
   * Feature test `tests/Feature/TradeLaporanMfeTest.php` lulus 100% (6 assertions).
5. **Tahap FE-5: Verifikasi Keseluruhan:**
   * Seluruh test suite (589 tests, 2.475 assertions) lulus 100% tanpa error.

#### 3. Status Fase FE: SELESAI (Aktif Produksi).
Sistem radar cerdas berbasis Grade Kualitas, dasbor ekskursi MFE interaktif, dan watchdog monitor kini beroperasi penuh.

---

### Fase FF – FH — Riset Kuantitatif Walk-Forward OOS, Perbaikan Pipeline Foreign Flow, Macro Risk Gate, & Microstructure (25–26 Nov 2026)

Berdasarkan audit forensik 628 closed trades (`+Rp 283,4 Jt`), 186.170 bar 15-menit (`intraday_prices`), 40.650 baris resmi `idx_daily_summaries`, dan evaluasi krisis Okt–Nov 2026 (`75 stop_loss = -Rp 25,97 Jt`):

#### 1. Ringkasan Hasil Walk-Forward OOS (Lolos vs Ditolak Jujur)
- **Fase FF-1 (Sizing, Breadth, Cluster Cap — 628 trades, 4 folds kronologis)** [`reports/research_ff1_sizing_breadth_cluster_20261126.md`]:
  - ✅ **LOLOS OOS — Grade-Weighted Sizing (`C=0%, B=50%, A=100%, A+=125%`)**: Meningkatkan WR `64,6% -> 67,5%`, PF `3,97 -> 4,74`, Total PnL `+228,97 -> +246,51 Jt`, memangkas SL `102 -> 80`, dan menekan MaxDD Krisis F4 `-8,88 -> -6,81 Jt`.
  - ✅ **LOLOS OOS — Conglomerate Cluster Cap (maks 1 posisi/kluster)**: Combo `Grade125 + ClusterCap=1` memangkas MaxDD `-61,3%` (`-10,20 -> -3,95 Jt`) dan mencetak **Calmar tertinggi `28,08`** (F4 Crisis MaxDD turun `-68%` ke `-2,81 Jt`).
  - ❌ **GAGAL OOS (DITOLAK) — Breadth Gate `< 35%` pada `GABUNGAN`**: Memblokir mean-reversion di hari merah menurunkan PF `3,97 -> 2,99` & memotong profit >50% (`+228,97 -> +92,53 Jt`).
- **Fase FF-2 (Exit Engine 15m Kronologis — 193–229 trades, Discovery vs Holdout Krisis)** [`reports/research_ff2_exit_engine_oos_20261126.md`]:
  - ✅ **LOLOS OOS — Trailing Stop Activation Buffer `2,0%` (`Peak >= Entry × 1,02`)**: Memenangkan KEDUA fold (Discovery PF `3,37 -> 3,48`, Holdout PF `1,01 -> 1,03`), WR naik `45,1% -> 50,8%`, PnL `+14,77 -> +16,63 Jt`, dan memangkas *negative trailing stop* `-74,5%` (`47 -> 12`).
  - ❌ **GAGAL OOS (DITOLAK)**: *ATR-Adaptive Trailing* (`PF 1,22`), *Partial TP 50/50 + Runner TS 3%* (`PF 1,27`), dan *Intrabar Low Hard SL* (`Holdout PF 0,73` vs `1,01` karena tersapu *morning flush* IDX).
- **Fase FG-1 & FG-2 (Perbaikan Data Inti & Macro Risk Gate)**:
  - ✅ **Root-Cause Fix `FetchIdxDailySummaryCommand`**: Memperbaiki filter `where('source', 'idx_scrape')` sehingga sinkronisasi Yahoo (`foreign_net=0`) tidak lagi memblokir scrape resmi BEI; berhasil mem-backfill **6.615 baris** (`2026-11-17` s/d `2026-11-25`, 0 gagal).
  - ✅ **Upgrade `IdxForeignFlowService`**: Menambahkan `streak_days` (hari beli/jual berturut-turut) & `participation_pct`.
  - ✅ **Baru `MarketBreadthAndMacroService`**: Menghitung breadth resmi BEI + *Overnight Macro Gate* (`USD/IDR`, `^IXIC`, `^GSPC`, `GC=F`, `BZ=F`) dan mengekspos `macro_risk_gate` di `SignalRadarService`.
- **Fase FG-3 (`RS_DEFENSIVE` 4-Year Walk-Forward OOS 2023–2026, 18 BigCap/Defensif)** [`reports/research_fg3_rs_defensive_20261126.md`]:
  - ❌ **GAGAL TOTAL OOS (DITOLAK — TIDAK DI-DEPLOY)**: Semua 5 varian mencatat WR `32,6%–37,9%`, PF `0,46–0,59`, rugi bersih `-102%` s/d `-248%` di seluruh tahun 2023–2026 (mengejar BigCap hijau di hari IHSG merah di BEI adalah *1-day bull trap*).
- **Fase FH-1 (*Intraday Microstructure* 186k bar 15m, Discovery vs Holdout)** [`reports/research_fh1_intraday_microstructure_20261126.md`]:
  - ✅ **LOLOS OOS TERKUAT — `Late-Session Volume Ratio (14:30–16:00)`**: Monotonik lintas kedua fold! `Dry Late (<15%)` = WR `29,0%`, PF **`0,71`** (Holdout WR `25,0%`, `-1,36%`); `Strong Late (30–45%)` = WR **`69,6%`**, PF **`5,16`** (Holdout WR **`73,5%`**, `+3,62%`); `Climax Late (>45%)` = PF **`5,93`** (Holdout `+5,03%`).
  - ✅ **LOLOS OOS — `Close vs Intraday VWAP`**: Penutupan di atas VWAP (`0%..+1,5%`) mencetak WR **`67,2%`**, PF **`3,73`** vs jauh di bawah VWAP (`<-1,5%`, WR `46,6%`, PF `2,19`).
- **Fase FH-2 (`DAY2_FLUSH_CATCHER` & *Regime-Gated BSJP*)** [`reports/research_fh2_day2_flush_bsjp_gate_20261126.md`]:
  - ❌ **GAGAL HOLDOUT OOS (DITOLAK — TIDAK DI-DEPLOY) — `DAY2_FLUSH_CATCHER`**: Discovery `PF 1,60`, tetapi Holdout Krisis jatuh ke `WR 43,4%`, `PF 0,98` (rugi bersih pasca fee `0,40%`). Skenario B dipertahankan murni sebagai rem pelindung Grade C (`0%`), bukan auto-entry.
  - ✅ **LOLOS OOS — *Regime-Gated BSJP***: Base BSJP (`n=701`, PF `0,66`) berbalik profit di kedua fold saat ditambah `Breadth >= 40%` (PF `1,10`) dan melompat ke **Holdout PF `1,84` (`+0,57%` net overnight)** dengan `Breadth >= 40% + Upper Wick <= 1,5% + Foreign Net Buy`.

#### 2. Status Fase FF–FH: SELESAI (Aktif Produksi untuk Fitur Lolos OOS).
Implementasi produksi terbatas ketat pada temuan yang lolos OOS (`TradeQualityGraderService`, `SignalRadarService`, `check_trailing_stop.py`, `FetchIdxDailySummaryCommand`, `IdxForeignFlowService`, `MarketBreadthAndMacroService`), terverifikasi full PHPUnit test suite dan commit atomik terbagi rata di 25–26 Nov 2026.

---

### Fase R1 — Uji GABUNGAN 2021–2025 (OOS mesin exit, Rp18 jt) — BERHENTI DI KALIBRASI §6.1 (30 Nov 2026)

- **Laporan lengkap:** [`reports/research_r1_gabungan_oos_2021_2025.md`](reports/research_r1_gabungan_oos_2021_2025.md) | **Kode read-only:** `quant/research_r1/` (`7/7` unit test `pytest` lulus).
- **Kualitas Data (§3.1 & §3.4):** Audit `stock_prices` membuktikan `source IS NULL` memuat tanggal libur/akhir pekan → dipakai murni `source='yahoo_history_incremental'` (`124.492` baris, `130` ticker). 11 ticker U1 bersih; 2 penyesuaian cache-only untuk `BNBR` (hapus 363 baris beku `3.800/vol=0`) & `COCO` (HMETD `2025-09-30`).
- **Hasil Gerbang Kalibrasi (§6.1 — GAGAL, uji 2021–2025 dihentikan sesuai §6.1 & §10):**
  - Trigger & entry akurat: `DB-in-Sim = 99,1%` (`212/214`), median selisih harga entry `0,000%`, `Sim-in-SQLite = 99,6%` (`279/280`). Namun `Sim-in-DB = 75,7%` (`67` sinyal ada di SQLite tetapi dilewati saat sinkronisasi MySQL) dan exit gagal (`corr = 0,6373 < 0,70`, `signMatch = 72,2% < 80%`, `DB avg +2,41%` vs `Daily Sim −0,61%`).
- **Temuan Forensik Kritis (`n=208` trade vs `intraday_prices` 15m kronologis murni):**
  - `135/214` (`63,1%`) trade DB dibuat terlambat (`≥1` hari) dan terekam memakai bug *hindsight peak* (`r_peak > best_trig["peak"]` + TS dicek sebelum SL di `check_trailing_stop.py`) serta *nominal fill* tanpa *gap-down slippage* (`56/81` SL persis `−3,50%`).
  - Korelasi DB vs 15m aktual pada `75` trade tepat waktu mencapai **`0,8565`**, tetapi jatuh ke **`0,4992`** pada `133` trade terlambat; rata-rata profit 15m aktual hanya **`+0,28%` gross (`−0,52%` net setelah biaya `0,8%`)** vs klaim DB `+2,47%`.
- **Rekomendasi:** **Tunda Challenge Rp18 jt (1 Des 2026)** hingga bug kronologis/slippage `check_trailing_stop.py` diperbaiki dan kalibrasi R1 diamandemen terhadap ground truth 15m aktual.

---

### Fase R2-A — Perbaikan Mesin Exit Live Kronologis, Real Fill Price, & Pencatatan Sinyal Dilewati (30 Nov 2026)

- **Mesin Exit Murni (`quant/drawdown_bounce_tracker/exit_engine.py`):** Fungsi murni `evaluate_exit()` (tanpa I/O/yfinance/Telegram) yang menelusuri bar 15m secara kronologis satu kali jalan, berhenti di trigger PERTAMA (SL dicek sebelum TS dalam bar yang sama), dan mengembalikan harga bar aktual (termasuk `min(Open, Close)` untuk gap-down SL di bar pertama hari itu). Seluruh konstanta strategi (SL `-3,5%`/`-3,0%`, TS `2%`/`2,5%`, aktivasi `+2%`) tetap dibekukan.
- **Refaktor Tracker Live (`check_trailing_stop.py`):** `compute_snapshot()` dan `check_position()` kini memakai `exit_engine.evaluate_exit()`, menghapus bug *hindsight peak* (`best_trig`) dan *nominal fill*. `SYNC_ALERT_CLOSE` memakai `exit_price` & `exit_at` riil; ditambahkan mode `--dry-run` (tanpa Telegram, tanpa menulis `open_positions.json`).
- **Perbaikan Jembatan PHP (`CheckTrailingStopAlertCommand`):** Menghapus fallback berbahaya yang menutup semua posisi open lintas tanggal/strategi; kini wajib cocok persis `(ticker, entry_date, strategy_label)` pada posisi `is_real = 0` (jika tidak cocok → `warn` & lewati).
- **Pencatatan Sinyal Dilewati (`skipped_signals` + `signals:backfill-skipped`):** Tabel baru `skipped_signals` merekam setiap sinyal yang dilewati di `DetectDrawdownBounceSignalCommand` (`blacklist`, `stock_missing`, `max_concurrent`, `grade_c`). Backfill sejak `2026-08-12` dari `tracker.sqlite3` menyimpan **83 baris** (`gabungan=69`, `momentum=10`, `bottom_rebound=2`, `bottom_to_top=2`).
- **Verifikasi:** `pytest quant/drawdown_bounce_tracker/` (`13/13` lulus, termasuk regresi fixture 15m asli `BRPT #759`), `--dry-run` pada 3 posisi open (`TINS` ×2, `BRPT`), dan full suite `php artisan test` hijau.

---

### Fase R2-B — Kolom P&L Jujur (`honest_*`), Restatement 263 Trade Forward, & UI `/trades/laporan` (30 Nov 2026)

- **Migrasi & Model (`Trade`):** Menambahkan 9 kolom nullable `honest_*` (`honest_exit_price`, `honest_exit_at`, `honest_result`, `honest_pnl_percent`, `honest_pnl_percent_net`, `honest_fee_pct`, `honest_method`, `honest_note`, `honest_computed_at`) tanpa menimpa kolom lama.
- **Command & Bridge (`trades:restate-honest-pnl` + `restate_honest_pnl.py`):** Memanggil `exit_engine.evaluate_exit()` yang sama dengan Tahap A pada bar 15m `intraday_prices` (`--dry-run` default, `--write`, `--fee=0.8`). Melewati `is_real = 1` (6 trade) dan `SIMULASI%` (370 trade). Menandai `no_15m_data` (12 trade pra-26 Agu) dan `price_scale_mismatch` (3 trade `ENRG #736/#737/#738` akibat perbedaan skala aksi korporasi `1,3542×` pra-ex-date `2026-10-05`).
- **Hasil Restatement (`reports/restatement_forward_pnl_20261201.md`, `n = 248` trade 15m bersih):** `gabungan` (`n=207`) turun dari `+2,46%` (PF `2,98`) ke `+0,06%` kotor / **`−0,74%` net** (`WR 39,1%`, `PF 0,67`, 53 berubah arah); `bottom_rebound` (`n=17`) **`−1,15%` net** (`PF 0,47`); `bottom_to_top` (`n=10`) **`−1,69%` net** (`PF 0,26`); `momentum` (`n=14`, sampel kecil pra-crash) `+2,52%` net (`PF 23,04`). Replay 81 sinyal dilewati (`skipped_signals`) = `−3,04%` net (`WR 22,2%`).
- **UI `/trades/laporan` & `trades.show`:** Menambahkan banner audit restatement, tabel perbandingan strategi forward berdampingan ("Tercatat (lama)" vs "Jujur (setelah biaya)"), kartu ringkasan memakai angka jujur dengan sub-label "angka lama: …", bagian "Sinyal dilewati (`skipped_signals`)" per alasan & strategi, serta panel Audit P&L Jujur pada detail trade. Kartu Transaksi Riil (`is_real`) tetap utuh.

---

### Fase R3-1 — Perbaikan Tampilan `/trades/laporan`: Ekuitas Forward Jujur, Label Statistik Lama, & Fix Overflow (30 Nov 2026)

- **Kartu Total Equity & Tabel Harian (`TradeController::buildPortfolioReport`, `app.js`, `laporan.blade.php`):** Menampilkan seri ekuitas forward jujur setelah biaya (`is_real=0`, non-`SIMULASI`, `honest_method='exit_engine_v1_15m'`, start Rp10 jt) dengan pewarnaan dinamis naik/turun (`-Rp5.319.777` / `-153,20%` pada GABUNGAN; `-Rp5.409.300` / `-154,09%` pada Semua Strategi), sementara angka lama tetap tampil kecil berlabel `angka lama (termasuk backtest, sebelum restatement)`. Fallback otomatis ke seri lama jika data `honest_*` kosong.
- **Label & Perhitungan Ulang Statistik Campuran:** `Realized Gain / Loss` dan `Episode Independen` (`groupIntoEpisodes` memakai `honest_pnl_percent_net`) kini menampilkan versi jujur dengan sub-label `angka lama`; `Avg R:R` dan metrik detail lain diberi label eksplisit `(angka lama)` warna netral.
- **Perbaikan Overflow Horizontal (`layouts/app.blade.php` & `laporan.blade.php`):** Menambahkan `min-w-0` pada `app-content-shell` & container banner, `break-all` pada tag `<code>`, serta `overflow-x-auto` pada tabel audit. Terverifikasi di Chromium headless (`scrollWidth <= clientWidth` pada lebar 375 / 768 / 1280 px, 0 console error) dan full suite `php artisan test` hijau.

---

### Fase R1-B — Kalibrasi 15m Jujur & Uji OOS GABUNGAN 2021–2025 (Akun Rp18 Juta) — VONIS: TIDAK LAYAK (30 Nov 2026)

- **Laporan lengkap:** [`reports/research_r1b_gabungan_oos_2021_2025.md`](reports/research_r1b_gabungan_oos_2021_2025.md) | **Amandemen terkunci sebelum uji:** `99d4e41` (`docs/research/R1_PLAN_gabungan_oos_2021_2025.md` A1–A4) | **Data skala Tahap 2:** `d708e8a` (`quant/research_r1/price_adjustments.json`, 11 aturan termasuk HMETD ENRG `1,3542×` & 8 sinyal artefak dikeluarkan).
- **Kalibrasi A1/A2 (`calibrate.py` memanggil `exit_engine.evaluate_exit` langsung):** Sanity check terhadap `trades.honest_pnl_percent` lulus sempurna (`max_diff = 0,0000 pp` pada 207 replay langsung / 201 cocok entry exact). Pada `270` sinyal bersih (max concurrent 2 → `cap3` = semua sinyal, `0` kena time cap 10 hari), **`D-close` lolos semua kriteria A2** (`corr = 0,6171 ≥ 0,60`, `mean_diff = −0,260 pp ≤ 0,50`, `sign = 74,07% ≥ 70%`) dan dikunci sebagai `E-main` (`D-low` gagal `−0,546 pp`, `D-mid` gagal `−0,686 pp`).
- **Hasil OOS 2021-09-02 s/d 2025-11-28 (`E-main = D-close`, Rp18 jt `3×Rp6 jt`, biaya `0,8%`, `0/6` hipotesis lulus → `TIDAK LAYAK`):**
  - **H1 GAGAL (U1):** `611` trade, WR `48,8%`, PF **`0,74`**, Rp18 jt → **Rp2.600.591 (`−85,55%`)** (`D-low` PF `0,65`, `D-mid` PF `0,66`).
  - **H2 GAGAL:** `0/4` tahun penuh positif (2022 `−10,03%`, 2023 `−44,83%`, 2024 `−30,67%`, 2025 `−51,26%`).
  - **H3 GAGAL:** GABUNGAN `−0,440%` vs entry acak `200×` `−0,236%` (`diff = −0,204 pp`, bootstrap CI95 `[−0,673, +0,287] pp`, `p = 0,79`).
  - **H4 GAGAL:** Akun `−85,55%` kalah jauh dari IHSG **`+39,99%`**; avg/trade `−0,440%` vs beli-diamkan jendela sama `−0,425%` (tahan tetap 10 hari justru `+0,967%`).
  - **H5 GAGAL (U2 `Rp100 M`):** `640` trade, WR `46,1%`, PF **`0,85`**, Rp18 jt → **Rp8.279.417 (`−54,00%`)**.
  - **H6 GAGAL:** Max DD **`−89,34%`** (`−Rp16.410.302`), runtun kalah terpanjang `17` kali.
- **Sensitivitas (§7):** **`RAPUH`** (`0/17` sel mencapai `PF ≥ 1,2`, bahkan pada biaya `0,4%` tetap `PF 0,95` / `−23,70%`).
- **Keputusan:** Challenge modal riil Rp18 juta tetap **DITUNDA**; `10/10` unit test `pytest quant/research_r1/` hijau.

---

### Fase R4 — Uji Momentum 2021-2025 (Akun Rp18 Juta) — VONIS: TIDAK LAYAK (30 Nov 2026)

- **Laporan lengkap:** [`reports/research_r4_momentum_oos_2021_2025.md`](reports/research_r4_momentum_oos_2021_2025.md) | **Amandemen terkunci sebelum uji:** `60359ee`, dikoreksi agar sama dengan gate §5.3 oleh `e776b10`.
- **Aturan dibekukan:** U1 (`BUMI`, `DEWA`, `BRPT`, `DSSA`), RSI14 Wilder `>60`, entry close hari berikutnya, exit `D-close` dengan stop loss `-3,5%`, trailing aktivasi `+2%`/pullback `2%`, Rp18 jt `3×Rp6 jt`, biaya `0,8%`.
- **Sanity 15 menit forward:** `25` sinyal, korelasi `0,6511`, selisih rata-rata `-0,746 pp`, kecocokan arah `80,00%`; **lanjut**. Replay `14` jurnal `trades` cocok hingga maksimum `0,0005 pp`.
- **H7 P-OOS 2021-2023 GAGAL:** U1 `158` trade, PF **`1,27`** (<`1,30`), Rp18 jt → **Rp24.403.175 (`+35,57%`)**. Karena U1 dan RSI 60 dipilih dari data 2024+, H7 adalah bukti utama dan gerbang wajib.
- **P-SEL 2024-2025 hanya informasi:** U1 `246` trade, PF `1,54`, return akun `+89,08%`; tidak dipakai sebagai bukti kelayakan.
- **P-ALL 2021-2025:** U1 `404` trade, PF `1,36`, Rp18 jt → **Rp36.934.039 (`+105,19%`)**, max DD `-20,04%` (`-Rp4.474.098`); H1 gagal karena PF <`1,50`, H2/H6 lulus.
- **Pembanding gagal:** H3 selisih vs entry acak hanya `+0,254 pp` dengan CI95 `[−0,510, +1,026]`; H4 trade `+0,794%` kalah beli-diam `+0,947%`, walau akun mengalahkan IHSG `+39,99%`.
- **Kontrol luas gagal:** U2 `>=Rp100 miliar` P-ALL PF **`1,00`**, return `+0,60%` (H5 gagal); U1-ext dilaporkan sebagai informasi pembanding.
- **Sensitivitas:** **RAPUH**; tidak semua dari 17 sel mencapai PF `>=1,20`. Tidak ada parameter/filter regime baru dipilih dari hasil ini.
- **Data dan batasan:** cache riset memakai `price_adjustments.json` (11 aturan), audit tetap mencatat lompatan `|ret| >=15%`; hasil memakai bar harian D-close, sedangkan sanity memakai 15 menit dan U2 mengandung survivorship bias.
- **Keputusan:** Challenge Rp18 jt tetap **DITUNDA**; jangan ubah kode live/DB/scheduler/Telegram atau mengaktifkan Momentum dengan uang sungguhan. `pytest quant/research_r1/` lulus `12/12`.









---

### Fase IL1 — Pola Low/High Intraday 22 Saham `trades` + Arsip 5 Menit — VONIS: BELUM ADA POLA LAYAK (1 Des 2026)

- **Data:** `intraday_prices` 15m (26 Agu–30 Nov 2026, ~69 hari/saham, hanya bar sejajar menit; bar 16:00 = closing auction dipisah) + 5m Yahoo 60 hari (9 Sep–30 Nov) untuk 16 saham. Biaya `0,8%` roundtrip, exit 15:45.
- **Jam low/high:** 15m — `41%` low & `48%` high harian terjadi di bar 09:00; 5m — `28%` low & `41%` high di 5 menit pertama. Low kedua tersering 14:30–15:30. Low-sebelum-high hanya `41%` hari (n=1.498).
- **Aturan entry jujur semuanya negatif:** beli 09:15 `-1,03%` (n=1.493), dip ≥2% jam 10:00 `-1,09%`, ORB 30 menit `-0,63%`, sesi 2 setelah pagi merah `-1,04%`, 5m dip-lalu-reversal `-0,98%` (n=51). Pembanding hindsight (beli tepat di low) `+1,66%`.
- **Jebakan yang ditemukan:** gap-down ≥3% tampak `+0,99%` (t=`+2,46`, n=96) tetapi saat di-cluster per tanggal jadi `-0,24%` (t=`-0,32`, 23 tanggal) — didorong 2 hari crash massal (16 & 19 Okt). **Tidak dipromosikan.**
- **Tindak lanjut (bukan fitur produksi):** `stocks:archive-intraday --interval=5m` dijadwalkan harian 16.25 WIB (backfill 60 hari: 475.582 bar, 131 simbol) supaya histori 5m terkumpul untuk uji ulang. Command kini melewati bar live yang belum selesai (timestamp tidak sejajar, mis. 11:59:51). `SignalRadarService` dikunci ke interval 15m agar tidak tercampur bar 5m.
- **Data yang masih kurang:** IEP pre-opening, orderbook, broker summary/running trade — tidak tersedia gratis.

---

### Fase IL2 — "Jebol ke Bawah → Balik Naik Ramai Pembeli → Keluar Saat Ramai Jual" — VONIS: TIDAK LAYAK (1 Des 2026, EKSPLORATIF)

- **Pemicu:** BUMI 115 (6 Nov) → 144 (30 Nov), +25%, setelah turun -41% dari 193 (21 Sep). Aturan dirancang dari kasus ini lalu **dikunci di header** `quant/research_il/breakdown_reclaim.py` sebelum uji universe.
- **Aturan:** breakdown close terendah 60 hari dalam 15 hari terakhir + turun ≥20% dari puncak 60 hari; masuk saat close pertama kali > SMA20, candle hijau, volume ≥1,5× rata-rata 20 hari (beli close t+1). Keluar: hari "ramai jual" (volume ≥1,5×, merah, close < kemarin), close < SMA20, atau stop -15%. Biaya 0,8%, likuiditas ≥Rp10 miliar.
- **Hasil 130 saham 2021-09→2026-11:** 129 trade, net rata-rata **-1,59%**, median -3,16%, win 31,8%, **PF 0,69**; entry acak dengan exit sama -0,18% → selisih -1,40 pp (CI95 [-3,34; +0,72]). Tanpa 5 trade terbaik -3,03%. Tahun 2026 paling buruk (-4,68%, n=58).
- **BUMI sendiri:** 4 sinyal historis, semuanya rugi (total -28,5%); kenaikan Nov 2026 **tidak tertangkap** (volume saat menembus SMA20 cuma 1,07–1,34×). Pantulan "ramai beli" 20 Okt (volume 4×) adalah jebakan: harga turun lagi -15% ke 115.
- **Catatan data:** `idx_daily_summaries` BUMI banyak bernilai 0 dengan frequency 0 (Sep–Okt) = hari gagal scrape, bukan aliran asing nol.
- **Keputusan:** tidak dipakai. Pertanyaan ikut-tren/aliran dana diteruskan ke R5 (aturan terkunci, sedang berjalan).

### Fase R5 — Ikuti Tren (IHSG & Saham) + Aliran Asing — VONIS: FILTER PASAR TERBUKTI, STRATEGI SAHAM TIDAK LAYAK (1 Des 2026)

- **Plan & amandemen:** `docs/research/R5_PLAN_trend_following_aliran_dana.md` (dikunci `2d587a6`). Laporan: `reports/research_r5_trend_following_20261201.md`. Kode `quant/research_r5/`, output `output/research_r5/`.
- **A — tren pasar IHSG 2001–2026:** MA50>MA200 (dipilih 2001–2012) **lulus gate** di 2013–2020 & 2021–2026: turun terdalam −22/−24% vs beli-diamkan −41/−46%, CAGR ±70% beli-diamkan. Rem, bukan mesin uang.
- **B — tren saham (akun Rp18 jt, 4 slot, 0,8%):** terpilih E3 (kuat 6 bln) + X2 (trailing 3×ATR). Cek 2013–2020: Rp18→21,4 jt, PF 1,35 (IHSG +38%). Cek 2021–2026: Rp18→20,8 jt, PF 1,45, satu trade +Rp6,3 jt dari total +Rp2,8 jt. H1/H2/H3/H4 gagal di kedua periode, H5 (DD ≤35%) lulus → **TIDAK LAYAK**.
- **C — aliran asing (94 hari, eksploratif):** asing beli terbanyak sudah naik +2,95% 5 hari sebelumnya (ikut harga); sesudahnya tidak searah. Data **bolong 22 Sep–30 Okt** (bug `yahoo_live_sync`, diperbaiki 25 Nov, belum di-backfill). KSEI di DB = `ksei_sample` (data contoh), wajib `--file`. Broker summary tidak ada. Hipotesis forward dikunci di laporan §4.
- **Perbaikan bug implementasi** (aturan tidak diubah): gate A salah pembanding, lookahead 1 hari, crash `KeyError`, CAGR, Calmar, harga U-WIDE belum terkoreksi, 26 lonjakan palsu data 58 saham. Rincian di laporan §5.
- **Keputusan:** challenge tetap ditunda; MA50>MA200 IHSG layak dipakai sebagai rem; E3+X2 boleh jadi paper forward test (pengumpul data, bukan bukti untung).

### Fase R6 — Keranjang 10 Saham Terkuat 6 Bulan + Filter Tren IHSG — VONIS: TIDAK LAYAK (risiko), TAPI KEUNGGULAN PERTAMA YANG TERBUKTI (1 Des 2026)

- **Aturan dikunci** `docs/research/R6_PLAN_keranjang_momentum_filter_tren.md` (`cb98f8c`) sebelum dijalankan. Laporan `reports/research_r6_keranjang_momentum_20261201.md`, kode `quant/research_r5/basket_momentum.py`.
- Rebalance bulanan 10 saham return-126 tertinggi (close>MA200, likuid), hanya saat IHSG MA50>MA200, biaya 0,8%, Rp18 jt.
- **Hasil:** 2004–2012 Rp18→284 jt (CAGR 36,5%, DD −34%, survivorship); **2013–2020 Rp18→33,9 jt (8,3% vs IHSG 4,2%)**; **2021–2026 Rp18→39,4 jt (16,8% vs IHSG −2,4%)**. Persentil vs 200 keranjang acak: 100 / 100 / 94.
- **Gagal G3** (DD −44% 2013–2015 saat IHSG −5%; −54% Jan–Mar 2026) dan G5 di 2013–2020 (BRPT dominan). Tanpa filter tren: 2021–2026 DD −75%.
- **Keputusan:** tidak untuk uang riil; arah riset terbaik sejauh ini. Lanjutan yang disarankan: rem risiko lebih cepat / batas per sektor / sizing volatilitas (dikunci dulu) + paper forward test.

### Fase R7 — Rem Risiko untuk Keranjang Momentum R6 — VONIS: TIDAK LAYAK (1 Des 2026)

- **Aturan dikunci** `docs/research/R7_PLAN_rem_risiko_keranjang.md` (`0d00daa`); laporan `reports/research_r7_rem_risiko_20261201.md`; kode `quant/research_r5/basket_risk.py`.
- Varian: A rem cepat (IHSG<MA50 → 50%), C bobot 1/volatilitas, D stop per saham <SMA50, ALL. Dipilih dari 2004–2012 by Calmar → **C** (1,03 vs A 1,01).
- C di uji: 2013–2020 4,1%/th DD −43% (kalah IHSG), 2021–2026 8,1%/th DD −50% → gagal G1/G2/G3 → **TIDAK LAYAK**. A paling seimbang (7,8%/DD −35%; 13,4%/DD −43%) tapi tidak terpilih; ALL DD −24/−33% tapi untung ≈ IHSG atau di bawahnya.
- Bug run pertama (bobot dipaksa sama tiap bulan → BASE ≠ R6) tertangkap oleh syarat reproduksi BASE; diperbaiki & semua varian dijalankan ulang, pilihan & vonis tidak berubah.
- **Kesimpulan seri R:** keunggulan momentum R6 nyata tapi datang bersama risiko jatuh ~45–55%; rem sederhana menurunkan untung ke level ≈ IHSG. Tidak ada strategi layak uang riil. Langkah jujur berikutnya hanya paper forward test.

### Paper Forward Test Keranjang Momentum (FWD-R6 & FWD-R6A) — DIMULAI 1 Des 2026

- Protokol terkunci `docs/research/FORWARD_BASKET_PROTOCOL.md` (`5d9af7a`): dua portofolio paper Rp18 jt (R6 persis, dan R6 + rem cepat A), keputusan pertama close 30 Nov 2026, evaluasi 12 bulan (E1 > IHSG, E2 DD ≤ 35%, E3 return > 0).
- Otomatis tiap hari bursa 18:30 WIB (digeser dari 17:15 pada 2 Des 2026; koreksi 3 Des: job 17:15 hari itu tidak jalan karena Mac tidur 14:31–18:23, bukan karena data Yahoo; hanya jadwal yang berubah; plus pengecekan bar final + retry 4x/10 menit, gagal tanpa log bila data hari itu belum final): `php artisan research:forward-basket` (segarkan harga final → `quant/forward_basket/run_forward.py`) → `storage/app/forward_basket/log.jsonl` (append-only, kini ikut di-commit) + `output/forward_basket/latest.json`. PAPER saja: tidak menyentuh `trades`, order, atau Telegram.
- Status awal (data 30 Nov): filter tren IHSG MATI (MA50 < MA200 sejak crash Okt) → kedua portofolio 100% kas. Masuk pertama terjadi di akhir bulan pertama saat filter hidup.
- Catatan teknis: snapshot harga 15:10 masih harga tengah sesi; skrip membuang data hari ini kalau dijalankan sebelum 16:30 WIB.

### Paper Forward Test Pola A (Jenuh Jual) & B (Hijau Kuat) — DIMULAI 1 Des 2026

- Asal: 7 tanggal beli BUMI yang ditandai user (4–30 Nov). Tanggal tak ditandai di periode sama ternyata sama untungnya (+18,4% vs +17,2%) → untung dari rally, bukan tanda. Dua pola diuji 2021–2026 saham likuid (tahan 20 hari, biaya 0,8%): A +1,2/+7,1/−3,5%, B +1,5/+6,1/−6,8% per periode; keduanya konsisten lebih baik dari beli acak (+2–5 pp) tapi absolut ikut arah pasar.
- Protokol terkunci `docs/research/FORWARD_PATTERNS_PROTOCOL.md` (`f6d09f4`). Jalan bersama `research:forward-basket` (18:30 WIB) → `quant/forward_basket/run_patterns.py`, log `storage/app/forward_patterns/log.jsonl`, /trades label `pola_jenuh_jual`/`pola_hijau_kuat` (paper).
- Sinyal pertama (1 Des): 7 pola B — ADRO, BREN, BRMS, BULL, INCO, MBMA, RAJA; masuk paper di close 2 Des, keluar hari bursa ke-20. Filter tren IHSG saat ini OFF (dicatat, tidak menyaring).

### Fase PC1 — Antrean Beli di Support Setelah Jatuh Tajam — VONIS: TIDAK TERBUKTI (2 Des 2026)

- Asal: tanda manual BUMI/DEWA/ENRG/BRPT, setelah crash 16 Okt membeli di low memberi +7% net, sebelum itu ≈ 0%. Protokol terkunci `docs/research/POST_CRASH_SUPPORT_PROTOCOL.md`, skrip `quant/research_pc1_postcrash_support.py`, dijalankan sekali di 103 saham likuid 2021–2026 (4 saham asal ide dikeluarkan).
- Hasil: 72 trade, net −1,05%/trade (CI −2,39…+0,32), 37,5% menang; kontrol (support di saham turun pelan) −0,98%. Selisih −0,07 poin, tidak ada tahun positif → semua kriteria inti gagal. Aturan "stabil" hampir tidak menangkap episode Okt 2026 (tertembus lagi 19 Okt).
- Jangan diubah-ubah di data yang sama. Jalur tersisa: uji maju diskresioner (tanda Beli saat kejadian + aturan jual terkunci).


### Fase DD1 — Bedah 641 trade + uji pantulan setelah jatuh dalam (2 Des 2026) — VONIS: TIDAK TERBUKTI
- Dari 641 trade tertutup hanya 6 yang `is_real=1`; 635 simulasi/backtest/paper. Entry cocok dengan rentang harga pasar dan `pnl_percent` = gross − 0,8% biaya (bukan data rekayasa), TAPI angka untung lama menggelembung oleh cara keluar: 292 trade gabungan `manual_close` ditahan median 1 hari dengan harga keluar di persentil ~74 rentang harian.
- Ukuran seragam (masuk open besok, keluar close hari ke-3, net 0,8%): 635 simulasi +0,60% rata-rata, menang 49,8% (lama: +3,57%, 65%). Gabungan +0,45% (lama +3,13%, jujur mesin exit −0,74%).
- 10 trade terbaik = 96% total untung; tanpa itu ≈ +0,03%. 84% trade sempat naik ≥2% dalam 5 hari, tapi median penurunan terdalam −6,1% (ATR ~7–8%/hari): "profit turun" = volatilitas dua arah + keluar, bukan sinyal salah.
- Di 23 fitur, hanya `dd20` yang lolos BH (q 0,012) + konsisten dua paruh; tekanan jual-beli (rasio volume, up/down volume, posisi close, aliran asing), hari, dan rezim IHSG tidak membedakan.
- DD1 (`docs/research/DEEP_DRAWDOWN_BOUNCE_PROTOCOL.md`, terkunci sebelum jalan, 2021–Nov 2025 di luar 5 saham asal ide): +1,18% (CI −0,70…+3,12), hanya 2 tahun positif → GAGAL. Periode penemuan di semua saham: −0,20%. Jangan setel ulang ambang di data yang sama.

### Fase DD2 — 6 aturan jual pada semua trade (2 Des 2026) — DESKRIPTIF
`docs/research/EXIT_VARIANTS_COMPARISON.md`, skrip `quant/research_exit_variants.py`. Trailing 5%→2/2,5/3% hampir identik (+0,05…+0,13%, CI memuat nol); T3 langsung −0,06%; TP3+stop 5% −1,10% (bermakna rugi); TP3 tanpa stop +0,59% dengan ekor −15,7% (5% terburuk), −54,7% (terburuk) dan rugi di entri acak. Di entri acak 2021–2025 semua aturan rugi 0,4–0,8%: aturan jual tidak menciptakan keunggulan. Aturan terkunci TIDAK diubah. Jebakan data: `entry_price` trades = harga mentah vs bar disesuaikan aksi korporasi (ENRG dkk) → harus diskalakan; posisi belum selesai jangan dibuang (bias sensor).

### Fase DE2 — Tanda manual uji maju dicerminkan ke /trades (2 Des 2026)
`ForwardMarkTradeSyncService` + perintah `trades:sync-forward-marks` (16:40 & 18:45 hari bursa) + pengait di `ChartAnnotationController` (pasang/geser/hapus). Label `tanda_manual_maju`, `is_real=false`, dibuat setelah ada data intraday hari itu, ditutup oleh aturan terkunci (tidak diubah). `isForward()` dipindah ke model `ChartAnnotation` (satu sumber aturan untuk jurnal /pola dan sinkron). Tes: `ForwardMarkTradeSyncTest` (7), suite 674 lolos. Per 2 Des belum ada tanda maju.

### Catatan 3 Des 2026 — kenapa arsip intraday 2 Des tidak jalan (dan koreksi diagnosis 17:15)
Log launchd/cron + `pmset -g log`: Mac (laptop, baterai) tidur 14:31→18:23 pada 2 Des, hanya bangun singkat (DarkWake ~45 dtk) di 15:18, 15:26, 15:36, 15:54, 16:31, 17:26, 17:32. `dailyAt` Laravel hanya cocok di menit persis, jadi job 15:10 fetch-history, 16:15 & 16:25 arsip intraday, 17:15 forward-basket, dan `stocks:sync-live` 5 menitan TIDAK berjalan (1 Des semua jalan tepat waktu). Diagnosis sebelumnya ("bar Yahoo belum final di 17:15") tidak didukung bukti dan sudah dikoreksi di dokumen. Pengecekan bar final tetap dipertahankan sebagai pengaman. Catatan sampingan: `schedule:run` dijalankan dobel (cron + launchd) tiap menit.

### Fase DF — Pengejar job pasca-pasar + tinjauan literatur strategi IDX (3 Des 2026)
- `scheduler:catch-up` (tiap menit 15:30–23:59 WIB hari bursa, `PostMarketCatchUpService`): cek DATA hari ini (harga harian ≥80% saham, bar 15m/5m ≥15:45, log forward basket) dan jalankan ulang fetch-history / arsip 15m / arsip 5m (+ sinkron tanda uji maju) / forward-basket yang belum ada hasilnya setelah jatuh tempo (15:30 / 16:35 / 16:45 / 19:20). Maks 3x/hari jeda 30 menit; selain fetch-history hanya jalan bila harga harian hari ini ada (libur bursa tidak memanggil Yahoo berulang). Alert Telegram/BSJP sengaja tidak dikejar. Batas: kalau Mac tidur sepanjang malam (tak bangun sebelum 23:59), tetap terlewat; arsip intraday tertambal oleh jendela 5 hari, forward-basket tidak.
- Tinjauan literatur `docs/research/LITERATURE_REVIEW_IDX_STRATEGIES.md`: aturan teknikal & bandarmologi = bukti lemah/melawan (sejalan dengan temuan internal); kandidat dengan bukti terkuat yang BELUM kita uji: net buy asing (data ada sejak Mei 2026), PEAD (butuh data laba), cum-dividen (butuh kalender, lemah di LQ45).

### Fase DG — Protokol uji net buy asing (FNB1) dikunci (3 Des 2026)
- `docs/research/FOREIGN_NET_BUY_PROTOCOL.md`: desil teratas FNB5 (net asing 5 hari / nilai transaksi), entry close t+1, tahan 10 hari, biaya 0,8%, universe value 20h >= Rp10 M; kriteria F1-F6 vs Universe EW & beli acak (seed 20261203). Dikunci sebelum melihat return; hanya cakupan data yang dilihat (130 hari, 965 saham). Lolos = lanjut paper forward >= 6 bulan, bukan bukti.

### Fase DH — Hasil FNB1 net buy asing: GAGAL (3 Des 2026)
- Desil teratas FNB5, tahan 10 hari, net: −1,91% vs universe −3,24% (excess +1,33 pp, t kohort 0,72). Gagal F1 (rugi) dan F5 (asing jual −1,10% malah lebih baik). Excess hilang di likuiditas ≥ Rp30 M. Sinyal tidak dipakai; tidak ada tuning lanjutan.
- Temuan data: `trade:sync-bsjp-live` (14:55 & 15:30) menulis baris `yahoo_live_sync` ke `idx_daily_summaries` yang menimpa data resmi IDX untuk 130 saham (16/25/27 Nov, 30 Nov). Empat tanggal sudah diambil ulang dari IDX. Penyebab diperbaiki di hari yang sama (Fase DI2).

### Fase DI2 — `trade:sync-bsjp-live` tidak lagi menimpa data resmi IDX (3 Des 2026)
- Penyebab: command menyinkronkan 2 bar Yahoo terakhir (kemarin & hari ini) dengan `updateOrInsert`, sehingga baris resmi kemarin untuk 130 saham tertimpa (volume/value/previous diganti, source jadi `yahoo_live_sync`). Juga bisa dipicu dari web (TradeController, SignalRadarService).
- Perbaikan: tanggal yang sudah punya data resmi (source != yahoo_live_sync) tidak disentuh; hanya tanggal tanpa data resmi yang diisi/diperbarui. Volume Yahoo = volume IDX (median rasio 1,0; 128 saham, 1 Des), jadi rasio volume BSJP hari ini vs kemarin resmi tetap sebanding.
- Verifikasi: 3 tes baru, suite 682 lulus; dijalankan di DB asli: 0 baris ditulis, 130 dilewati, isi tabel tidak berubah; tidak ada lagi baris yahoo_live_sync maupun hari < 900 saham.

### Fase DJ — Mode live chart (3 Des 2026)
- Bug: chart hanya memakai arsip intraday (12:10/16:15/16:25), jadi candle hari berjalan tidak ada; polling quote 15 detik menempelkan harga hari ini ke candle terakhir arsip -> candle palsu (RAJA: candle 2 Des 16:00 tampak 488->505).
- Mode live (tombol "Live", default nyala; trade open & Lab Pola): server menggabungkan bar Yahoo terbaru (`YahooLiveBarsService`, cache 20 dtk) ke payload; chart diperbarui di tempat tiap 30 dtk pada jam bursa tanpa mengubah zoom. Harga Yahoo IDX tertunda ±10 menit.
- Hanya tampilan: tidak ditulis ke intraday_prices/stock_prices, sehingga jurnal tanda, trailing terkunci, dan forward test tetap memakai data arsip.
- Verifikasi: 4 tes baru, suite 686 lulus, dicek di browser saat bursa buka (1D/15m/5m).

### Fase DK2 — Alert Telegram mengikuti aturan tiap trade (3 Des 2026)
- Bug: tracker 15 menit (`check_trailing_stop.py`) menerapkan trailing 2%/SL 3,5% ke SEMUA posisi open, termasuk 7 trade pola uji maju (aturan: tahan 20 hari, tanpa SL/target) dan tanda manual DEWA (aturan terkunci 5% -> 2,5% setelah +10%). Menurut scheduler.log, BULL dan RAJA (pola) sudah mendapat alert trailing 3 Des pagi yang mengklaim "otomatis ditutup"; trade di jurnal tetap open (label tidak cocok), tetapi auto-close memetakan strategi tak dikenal ke 'gabungan' sehingga bisa menutup posisi lain di ticker/tanggal sama.
- Perbaikan: `own_exit_rule()` melewati POLA_* dan TANDA_MANUAL_MAJU (tanpa alert/flag/SYNC_ALERT_CLOSE); /status menampilkan aturannya, bukan level stop 2%; strategi tak dikenal tidak lagi dialihkan ke 'gabungan'.
- Baru: `trades:alert-forward-marks` (tiap 15 menit 09:00-16:30) memakai `ChartTrailingStopService` + bar Yahoo berjalan (tertunda ~10 menit); maksimal 2 pesan per tanda (dirapatkan, titik jual); tidak menutup trade (penutupan tetap dari arsip). Pola sengaja tanpa alert jual.
- Verifikasi: suite 694 lulus, 16 tes Python lulus, dry-run di data asli (DEWA 268: puncak 278, level jual 264). Belum terbukti: pengiriman Telegram nyata dari command baru (belum ada kondisi pemicu).

### Fase ID1 — Backtest "target 3% per hari" dan tembus resisten, bar 5 menit (3 Des 2026, eksploratif) — NEGATIF
- `quant/research_id1_intraday_target3.py` -> `output/research/id1/result.json`. 57 saham likuid (nilai harian >= Rp50 M), 2.067 saham-hari, 16 Sep–2 Des 2026 (55 hari, IHSG −15,9%: satu rezim turun). Entry open bar berikutnya +1 tick, TP +3% / tanpa stop, stop 2%, stop 3%, keluar hari itu; fee 0,4%.
- Rata-rata net per trade (TP3 tanpa stop): beli 09:15 −1,22% (TP kena 22,6%); higher-low pagi −0,64%; tembus high pagi −0,37%; +volume −0,45%; tembus high 4 hari −0,80%; +volume −1,12%. Semua varian dan semua stop negatif; tanpa biaya hanya −0,44%..+0,37%.
- Satu sinyal acak per hari, modal penuh, 55 hari: median modal 100 -> 50..62.
- Setelah tembus high 4 hari: sempat +3% 22%; tutup balik di bawah resisten 46%. DEWA saja: 7 kejadian, 2 sempat +3%, 3 gagal (sampel kecil).
- Keterbatasan: data pendek, bukan OOS, tanpa order book/running trade.

### Fase DK3 — Kartu & garis chart trade tanda manual mengikuti aturan terkunci (3 Des 2026)
- Bug: halaman trade tanda manual memakai level generik: stop awal 254 yang tidak ikut naik, "Trailing Belum Aktif / puncak 268" (rumus 2% yang melewati hari beli, padahal puncak live 282), dan target 281 buatan (+5% cadangan karena target_1 = 0). /trades dan /trades/live juga memakai trailing 2%.
- Perbaikan: `ForwardMarkLevelService` (dipakai juga oleh alert Telegram) jadi satu sumber angka: arsip + bar Yahoo berjalan. Kartu detail trade (Level Jual / Puncak sejak beli / Tanpa target), kartu /trades, Live Monitor, garis chart, garis jejak tanda uji maju pada mode live, dan panah BUY di candle jam beli. Strategi lain tidak berubah.
- Tampilan saja: tidak menutup trade, tidak menulis tabel harga. Verifikasi: 6 tes baru, suite 700 lulus, dicek di browser dengan data asli (level jual 266, puncak 282).

### Fase PA1 — Tombol "Pola" di chart + uji label terhadap beli acak (3 Des 2026) — label TIDAK terbukti unggul
- Fitur: `ChartPatternDetector` (payload `patterns` di /trades/{id} dan /pola/{kode}): bullish/bearish engulfing, hammer, shooting star, doji; garis resisten/support (puncak/lembah 3 candle kiri-kanan, minimal 3 sentuhan, 100 candle terakhir); tanda tembus/jebol. Hanya candle selesai, tanpa data masa depan, candle < 4 fraksi harga tidak diberi label. Label ditampilkan pada 120 candle terakhir. Keterangan, bukan sinyal.
- Uji: `php artisan patterns:evaluate --interval=15m` -> `output/research/pa1/result_15m.json`. 91 saham likuid (rata-rata nilai hari sebelumnya >= Rp20 M), 67 hari (2 Sep–3 Des 2026). Beli open candle berikutnya; pembanding semua saham pada tanggal+jam sama; t per tanggal.
- Hasil bersih (setelah 0,4%) 4 candle / tutup hari: BE+ −0,40/−0,30; BE− −0,38/−0,48; hammer −0,65/−0,81; shooting star −0,47/−0,43; doji −0,44/−0,42; tembus −0,47/−0,43; jebol −0,40/−0,57. SEMUA negatif.
- Selisih vs acak: tidak ada yang unggul. Hammer malah lebih buruk dari acak dalam 4 candle (t −2,96), satu dari 14 perbandingan, jadi jangan disimpulkan kuat. Tembus resisten t 0,75/1,2 (tidak signifikan).
- Keterbatasan: satu periode pendek (IHSG turun), hanya bar 15m (5m/harian belum diuji), arah turun dinilai dari sisi beli. Aturan dikunci 3 Des 2026; uji maju: tambah `--from=2026-12-04` setelah data terkumpul. Pola bentuk besar (double top, segitiga, bendera) = tahap 2, belum dibuat.

### Fase PA2 — Tombol "Bentuk": double top/bottom, segitiga, bendera (3 Des 2026) — TIDAK terbukti unggul
- `ChartShapeDetector` (payload `shapes`), aturan tetap ditulis sebelum hasil uji dilihat. "Sah" = candle ditutup menembus garis (maks 30 candle setelah puncak/lembah terakhir; bendera maks 20 candle); "terbentuk" digambar putus-putus. Double top: dua puncak selisih <= 0,5 rata-rata rentang, jarak 5–60 candle, kedalaman >= 2 rata-rata rentang, didahului kenaikan. Segitiga: 2 puncak + 2 lembah terakhir (atap rata / dasar rata / simetris). Bendera: tiang >= 5 rata-rata rentang dalam 8 candle, koreksi <= 50%, kemiringan melawan tiang. Double bottom dan bear flag = cermin.
- Tes tanpa data masa depan: kejadian sah pada potongan data sama persis dengan data penuh (deret acak 700 candle, 5 potongan).
- Uji `patterns:evaluate --interval=15m` (sama dengan PA1; angka PA1 tidak berubah). Bersih setelah 0,4% (4 candle / tutup hari): double top −0,53/−0,90 (n 572); double bottom −0,47/−0,28 (538); segitiga naik −0,43/−0,46 (897); segitiga turun −0,38/−0,28 (806); bull flag −0,26/−0,17 (265); bear flag −0,13/+0,49 (327).
- Bear flag tutup hari +0,49% BUKAN keunggulan: selisih vs acak hanya +0,05% (t 0,36), artinya saham lain di jam yang sama juga naik. Double top tutup hari lebih buruk dari acak (t −2,09, searah buku), tetapi dari 26 perbandingan satu hasil seperti ini wajar karena kebetulan.
- Keterbatasan sama dengan PA1: 67 hari, IHSG turun, bar 15m saja.

### Fase PA3 — Rapikan toolbar chart (3 Des 2026)
- Penyebab utama berantakan: `public/build` masih hasil build 30 Nov, sehingga class Tailwind yang ditambahkan sesudahnya (jarak antar tombol, warna tombol aktif, dll.) tidak ada. Diperbaiki dengan `npm run build`. `public/build` tidak ikut git: setelah menarik perubahan view, jalankan `npm run build`.
- Toolbar disusun ulang: baris waktu + Live/layar penuh; baris Indikator (menu), Pola, Bentuk, Tandai (+magnet & penggaris sebagai ikon), dan Jual otomatis (pengaturan di dalam menu). Panel Pola & Bentuk jadi daftar berkolom. Fungsi tidak diubah.
- Verifikasi: 714 tes lulus; dicek di browser lebar 1100 dan 375.

## Fase PA4 — Panel Pola dan Bentuk dalam bahasa awam (3 Des 2026)

Diminta user: panel terasa samar dan bias. Perubahan tampilan saja, aturan detektor TIDAK berubah (tetap dikunci 3 Des).

- Nama awam (Dua puncak, Dua lembah, Bendera naik/turun, "Hijau menelan merah", dst.); badge "TERBENTUK" diganti **BELUM JADI** (kata lama terbaca seolah sudah jadi), "SAH" jadi **SUDAH JADI**.
- Bentuk yang sedang ditunggu tampil sebagai kartu: arti, syarat jadi, syarat batal, jarak harga ke batas, kata buku, dan hasil uji kita (angka hanya ditampilkan di grafik 15 menit; grafik lain ditulis "belum diuji").
- Bentuk yang sudah jadi dilipat ke "Riwayat"; di chart hanya digambar yang belum jadi + satu riwayat yang diklik.
- "Hitung sebelum beli": ruang ke resisten, rugi bila level jual awal (dari pengaturan Jual otomatis) tersentuh, biaya ±0,4%. Hitungan saja, tidak ada saran beli/jual.
- Penjelasan dan angka uji disalin ke `app/Services/Trading/ChartPatternGuide.php` (dicocokkan dengan result_15m.json: 13 kode, 0 beda).
- Belum dikerjakan: uji gabungan sinyal (usulan KF1: tembus/bentuk naik + volume ≥1,5× + di atas MA20 + IHSG di atas penutupan kemarin; lulus bila untung setelah biaya, t ≥ 2 vs acak, n ≥ 100, lalu uji maju). Menunggu persetujuan user.

## Fase PA5 — Uji gabungan sinyal KF1: aturan dikunci SEBELUM dijalankan (3 Des 2026)

Disetujui user ("Ya, uji gabungan"). Aturan ditulis dan di-commit sebelum satu pun hasil dilihat. Tidak boleh diubah lalu diuji ulang pada data yang sama.

- **Data:** bar 15 menit `intraday_prices` sampai 2 Des 2026 (3 Des dikeluarkan: arsip baru sampai 11:45). Saham layak seperti PA1 (rata-rata nilai transaksi hari-hari sebelumnya ≥ Rp20 M, minimal 5 hari). Hanya candle selesai.
- **Pemicu:** tembus resisten, double bottom, segitiga tembus naik, atau bendera naik yang SAH (detektor chart apa adanya). Beberapa pemicu di candle yang sama dihitung satu.
- **Volume:** volume candle pemicu ≥ 1,5 × rata-rata 20 candle sebelumnya.
- **Arah saham:** close candle pemicu > MA20 (20 close termasuk candle itu).
- **Arah pasar:** IHSG (`COMPOSITE`, bar 15 menit terakhir ≤ jam candle pemicu) > close bar 15 menit terakhir hari bursa sebelumnya.
- **Transaksi:** beli di open candle berikutnya (hari sama), jual di close candle terakhir hari itu, biaya 0,4%.
- **Pembanding:** semua saham layak yang dibeli pada tanggal dan jam yang sama; t dihitung per tanggal.
- **LULUS hanya bila ketiganya:** n ≥ 100, rata-rata setelah biaya > 0, dan selisih vs acak positif dengan t ≥ 2. Bila lulus, tetap wajib uji maju mulai 4 Des sebelum dianggap apa pun.
- **Hanya keterangan (bukan penentu lulus):** horizon 4 candle, dan hasil bertahap (pemicu saja, +volume, +volume+MA20, lengkap).
- **Keterbatasan:** periode ini sudah pernah dilihat pada PA1/PA2 (eksploratif), hanya ±3 bulan, 5 menit dan harian tidak diuji. Harapan awal rendah (aturan jebol-lalu-reclaim+volume, IL2, gagal).

### Hasil KF1 (dijalankan 3 Des 14:38, data 2 Sep–2 Des, 66 hari, 91 saham) — TIDAK LULUS

`php artisan patterns:evaluate-combo --to=2026-12-02` → `output/research/pa5/result_15m.json`. Dijalankan sekali.

| Tahap | n | Tutup hari, bersih | Beli acak, bersih | Naik | t | 4 candle, bersih | t |
|---|---|---|---|---|---|---|---|
| Pemicu saja | 3.801 | −0,39% | −0,45% | 36,8% | 1,00 | −0,44% | 0,56 |
| + volume 1,5× | 1.545 | −0,38% | −0,47% | 40,6% | 0,93 | −0,45% | 0,33 |
| + di atas MA20 | 1.476 | −0,39% | −0,48% | 40,4% | 0,90 | −0,46% | 0,21 |
| **Lengkap KF1 (+ IHSG naik)** | **1.057** | **−0,29%** | **−0,43%** | **40,6%** | **0,27** | −0,44% | −0,33 |

Syarat: n ≥ 100 ya; untung setelah biaya TIDAK (kotor ≈ +0,11%, biaya 0,4%); kalahkan acak t ≥ 2 TIDAK (t 0,27).
Kesimpulan: konfirmasi gabungan tidak menghasilkan keunggulan yang bisa dibedakan dari kebetulan. Tidak diuji maju, tidak ditampilkan sebagai sinyal, dan aturan tidak disetel ulang pada data ini.

## Fase PA6 — Uji pemicu yang sama di grafik HARIAN: aturan dikunci SEBELUM dijalankan (3 Des 2026)

Disetujui user ("Ya, uji harian"). Ditulis dan di-commit sebelum satu pun hasil dilihat. Tidak disetel ulang pada data yang sama.

- **Data:** `stock_prices` sumber `yahoo_history_incremental` (Sep 2021 – 2 Des 2026), disesuaikan dengan `quant/research_r1/price_adjustments.json`; IHSG harian dari `quant/forward_basket/cache/ihsg.csv`.
- **Saham layak:** rata-rata nilai transaksi 20 hari sebelumnya ≥ Rp20 M. Hari beli harus ada volume. Jendela dengan perubahan close harian > 35% (dari 20 hari sebelum sinyal sampai akhir masa tahan) dibuang untuk sinyal DAN pembanding (artefak data/aksi korporasi).
- **Aturan sama persis dengan KF1:** pemicu (tembus resisten, double bottom, segitiga tembus naik, bendera naik; detektor chart apa adanya) + volume ≥ 1,5 × rata-rata 20 hari sebelumnya + close > MA20 + IHSG hari itu ditutup di atas hari sebelumnya.
- **Transaksi:** beli di open hari bursa berikutnya, jual di close hari ke-10 (hari beli = hari ke-1), biaya 0,4%.
- **Pembanding:** semua saham layak pada tanggal sinyal yang sama, masa tahan sama.
- **t dihitung dari rata-rata selisih per BULAN** (masa tahan saling tumpang tindih, jadi per tanggal akan menggelembungkan t).
- **LULUS hanya bila keempatnya (tahap lengkap, 10 hari):** n ≥ 100; rata-rata setelah biaya > 0; selisih vs acak > 0 dengan t ≥ 2; selisih vs acak positif di KEDUA paruh (sampai 30 Apr 2024, dan sesudahnya). Bila lulus tetap wajib uji maju mulai 4 Des.
- **Hanya keterangan:** masa tahan 5 dan 20 hari, hasil bertahap, dan rincian per pemicu (tanpa syarat tambahan).
- **Keterbatasan:** daftar saham adalah yang dipantau SEKARANG (bias bertahan hidup, angka mutlak terlalu bagus; selisih vs acak lebih adil); periode ini sudah dipakai riset lain (R1–R7).

### Hasil PA6 harian (dijalankan 3 Des, sinyal 30 Sep 2021 – 25 Nov 2026, 111 saham layak) — TIDAK LULUS

`python3 quant/research_pa6/export_daily.py` lalu `php artisan patterns:evaluate-daily` → `output/research/pa6/result_daily.json`.

| Tahap (tahan 10 hari) | n | Bersih | Acak bersih | Naik | Selisih per sinyal | t bulanan | Paruh 1 / 2 |
|---|---|---|---|---|---|---|---|
| Pemicu saja | 1.971 | +0,07% | +0,22% | 43,7% | −0,15 | −0,24 | +0,04 / −0,30 |
| + volume 1,5× | 715 | −0,05% | −0,06% | 41,7% | +0,01 | −1,03 | −0,03 / +0,04 |
| + di atas MA20 | 689 | +0,13% | −0,00% | 42,1% | +0,14 | −0,50 | +0,01 / +0,22 |
| **Lengkap (+ IHSG naik)** | **472** | **+0,62%** | **+0,34%** | **42,2%** | **+0,28** | **−0,87** | +0,50 / +0,13 |

Syarat: n ≥ 100 ya; untung setelah biaya ya (+0,62%); kalahkan acak t ≥ 2 TIDAK (t −0,87); positif dua paruh ya.
Selisih per sinyal positif tetapi t bulanan negatif: hanya 30 dari 60 bulan yang mengalahkan acak, dan bila tiap bulan berbobot sama selisihnya −0,59%. Keunggulan datang dari bulan-bulan yang sinyalnya banyak, bukan konsisten. Masa tahan 5 dan 20 hari juga t < 1.
(Kolom `selisih_bulan_biasa_pct` dan `bulan_unggul` ditambahkan setelah run pertama untuk menjelaskan ini; seluruh angka lain identik.)
Per pemicu (hanya keterangan, tidak boleh dipakai memilih): tembus resisten −0,63; double bottom +0,91 (t 0,51); segitiga naik −0,26; bendera naik +2,81 (n 121, t 1,42).
Kesimpulan: tidak diuji maju, tidak dijadikan sinyal, aturan tidak disetel ulang pada data ini.


## Fase OPT1 — Web terasa berat saat main chart (3 Des 2026)

Keluhan user: chart tidak mulus. Diukur dulu di `/pola/DEWA` (45 tanda Beli), lalu diperbaiki.

**Penyebab**
1. **Garis stop trailing menumpuk (bug).** Series garis disimpan di state Alpine, sehingga `removeSeries()` menerima proxy, melempar "Value is undefined", dan errornya ditelan `try/catch`. Tiap gambar ulang (tiap 30 detik saat live, dua kali) menambah ±45 garis tanpa membuang yang lama. Efek samping: garis lama tetap tampil setelah pengaturan jual diubah atau satu tanda difokuskan.
2. **`/chart-annotations/trailing` lambat:** tiap tanda memuat ulang bar 5m, 15m, dan harian.
3. Permintaan trailing bisa berjalan bersamaan dan saling menumpuk; pindah tab memicu unduh ulang.
4. Pencarian candle per tanda dan nilai hover menelusuri seluruh array.

**Perbaikan:** garis disimpan di luar Alpine dan hanya digambar ulang bila datanya berubah; objek chart tidak lagi diproxy; `ChartTrailingStopService::preload()` memuat arsip sekali per saham (dipakai endpoint trailing, posisi, dan jurnal `/pola`); satu permintaan trailing dalam satu waktu; jeda 15 detik untuk unduh ulang karena pindah tab; belah dua + Map untuk pencarian.

| Diukur | Sebelum | Sesudah |
|---|---|---|
| Gambar ulang tanda & garis di browser | 1.114–2.807 ms, makin lama makin berat | 3–13 ms |
| `/chart-annotations/trailing` DEWA | 3.588 ms, 215 query | 196 ms, 7 query (live: 103 ms) |
| Laman `/pola` | 7.463 ms, 599 query | 562–729 ms, 36–39 query |

**Cek kesamaan:** 786 simulasi (semua tanda, arsip dan bar live, 3 variasi aturan) identik dengan kode lama; 2.225 pencarian candle di 5 timeframe identik; aturan terkunci tidak berubah. 721 tes lulus.
**Belum diukur:** kemulusan geser/zoom (tab pratinjau tersembunyi, animasi tidak jalan).

**Laman lain yang berat (sekali ukur lewat CLI, belum diubah):** `/evaluasi` 457 detik (2.656 query, HTML 1 MB); `/trades/radar` 18 lalu 7 detik (±350 query); `/analytics` 11 lalu 7 detik; `/backtest` 42 detik pertama kali lalu 0,1 detik.

## Fase OPT2 — Laman Evaluasi, Signal Radar, Analytics (3 Des 2026)

Disetujui user ("Ya, percepat").

**Penyebab**
- `ResearchPredictionFeatureService` dibuat baru untuk tiap saham: peringkat lintas saham membaca semua 58 CSV (±3,4 dtk) dan IHSG, diulang untuk 132 saham.
- `PriceSeriesService` memuat seluruh riwayat harga walau yang dipakai 1–60 hari.
- API prediksi memakai RandomForest `n_jobs=-1` untuk satu baris (kolam thread membuatnya ±2× lebih lambat).
- Signal Radar meminta Yahoo satu per satu (±79 permintaan saat cache habis).

**Perbaikan:** data mahal dipakai bersama dan disimpan (dihitung ulang bila CSV berubah); query harga dibatasi tanggal; `n_jobs=1` saat serving; Yahoo diminta berbarengan (8 per kelompok); `/evaluasi` membaca hasil `evaluasi:refresh` (jadwal tiap 30 menit, 06.00–22.00, berkas `storage/app/evaluasi_snapshot.json`).

| Diukur | Sebelum | Sesudah |
|---|---|---|
| `/evaluasi` | 457 dtk | 0,13 dtk (hitung di belakang ±38 dtk) |
| `/trades/radar` saat cache habis | 14,7–18 dtk | ±3,7 dtk (hangat ±1,1 dtk) |
| `/analytics` | 7–11 dtk | 1,5 dtk |
| `/backtest` pertama kali | 42 dtk | 9 dtk |

**Cek kesamaan:** 924 seri harga (semua saham) identik; 396 baris fitur riset identik; 12 saham dibandingkan penuh dengan jalur lama identik; label API prediksi identik (beda probabilitas < 1e-15). 725 tes lulus.

### TEMUAN (belum diperbaiki): semua 132 saham diprediksi "UP" dengan keyakinan 0,34
Bukan akibat percepatan (jalur lama menghasilkan sama). `data/stocks/*.csv` berakhir 28 Agu 2026 dan `data/IHSG.csv` 21 Jul 2026, sedangkan harga di database sampai 3 Des 2026. `buildForDate()` mencari baris CSV tepat pada tanggal acuan, tidak ketemu, sehingga SEMUA fitur teknikal dan rezim bernilai null dan model mengeluarkan jawaban yang sama untuk tiap saham. Status "Bullish Support" di laman Evaluasi/DSS saat ini tidak berarti apa-apa.

---

### Fase IL3 — Bedah `jakeschincariol/day-trader-skill` + uji aturan ORB-nya di IDX — NEGATIF (3 Des 2026, eksploratif)

- **Isi repo:** 11 skill Claude + tool Python untuk saham AS (Yahoo, Nasdaq, SEC, Alpaca): scanner → berita → entry → exit → "Time Machine" (10.000 replay + histori setup) → ukuran posisi → cek risiko → broker. Tidak ada model ML/sentimen; di `timemachine.py`, `scan.py`, `exit.py`, `size.py` tidak ditemukan kata commission/slippage/fee.
- **Aturan inti diuji** (`quant/research_il/orb_repo_idx.py`): ORB 15 menit, close di atas range, stop tengah range, target 1R/2R, flat 15:45; bar 5m IDX 9 Sep–2 Des 2026, 119 saham, 1.903 trade.
- **Hasil:** tanpa biaya sudah negatif (1R `-0,16%`/trade, PF 0,85; 2R `-0,07%`, PF 0,94); biaya 0,8% → 1R `-0,96%` (PF 0,38), 2R `-0,87%` (PF 0,48); per tanggal t=`-9,6`/`-8,1`. **Tidak diadopsi sebagai sinyal.**
- **Yang layak ditiru (bukan sinyal):** rencana stop/target ditulis sebelum masuk, ukuran posisi dari rugi maksimum, cek batas risiko, laporan peluang jujur sebelum entry — wajib ditambah biaya 0,8% dan lot 100.

## Fase DSS1 (3 Des 2026) — Semua saham diprediksi UP: diperbaiki

**Gejala:** 132 saham diprediksi UP dengan confidence 0,34.

**Penyebab:** fitur dibaca dari `data/stocks/*.csv` (data latih). Berkas 10 saham resmi + BUMI/DEWA berhenti 28 Agu,
41 saham berhenti 22 Apr, 77 saham tidak punya CSV, `data/IHSG.csv` berhenti 21 Jul. Tanggal acuan tidak ada di CSV,
semua fitur null, dan model tetap menjawab (jawaban yang sama untuk semua).

**Perbaikan:**
- Salinan harga khusus serving di `storage/app/serving_prices` (130 dari 132 saham + IHSG; BMRT dan ELITT kosong di
  Yahoo), diisi `prediction:refresh-serving-prices` (±25 detik), dijadwalkan per jam dengan `--if-stale` supaya tetap
  terambil bila laptop mati pada 16:30. Bar hari berjalan sebelum 16:30 dibuang. Data latih tidak disentuh.
- Saat serving boleh memakai baris terakhir sebelum tanggal acuan, maksimal 5 hari kalender. Ekspor data latih tetap
  menuntut tanggal persis.
- Fitur teknikal tidak lengkap = model tidak dipanggil, status "Data Tidak Cukup" (tidak diganti heuristik).
  Backtest melewati jendela tanpa data, tidak lagi menghitungnya sebagai tebakan.

**Hasil (3 Des 17:34):** UP 51, FLAT 8, DOWN 71, tanpa data 2; confidence 0,35–0,63 (median 0,41).

**Cek model sesudah masa latih** (V6A, 10 saham resmi, 22 Jul–26 Nov 2026, n=900 baris saling tumpang tindih,
peringkat lintas saham dihitung di antara 10 saham seperti saat latih, label ±1,5% / 5 hari): akurasi 40,4%,
macro-F1 0,40; selalu menebak kelas terbanyak 33,8%. Saat menebak UP, benar naik 40,4% (porsi dasar 33,8%).
Sejalan dengan walk-forward (40,2%): sedikit di atas acak, sekitar 6 dari 10 tebakan tetap salah. Bukan sinyal beli.

**Perbandingan dengan CSV lama** (14 dan 21 Jul, 12 saham): fitur jendela pendek sama; selisih kecil pada
return_20d/EMA karena CSV lama memuat baris hari libur bervolume 0 (14, 15, 27, 28 Mei) yang kini tidak ada di Yahoo.

**Belum diperbaiki:**
- Penyegaran mingguan data LATIH terakhir jalan 30 Agu (Minggu 01:00, kemungkinan laptop mati), dan `data/IHSG.csv`
  ditolak validasi (`missing_price_values`). Retrain tidak menyerap harga baru. Tidak diubah tanpa persetujuan.
- Peringkat lintas saham saat serving dihitung atas semua saham, saat latih hanya 10 saham resmi (sudah berbeda
  sejak sebelumnya).
- Model dilatih pada 10 saham resmi; untuk saham lain akurasinya belum diukur.
- Backtest BUMI/DEWA masih mengirim `market_regime_bullish`/`regime_duration` kosong ke model khusus.

---

### Fase TM1 — Time Machine: uji 12 strategi + profil risiko + uji kejujuran — PLAN DITULIS, BELUM DIJALANKAN (3 Des 2026)

- **Plan:** `docs/research/TM1_PLAN_time_machine_uji_strategi.md` (sumber kebenaran; perubahan hanya lewat amandemen bertanggal).
- **Asal:** user tertarik "Time Machine" di repo `jakeschincariol/day-trader-skill` (IL3) dan ingin strategi tahan beberapa hari.
- **Isi:** 7 strategi kita (GABUNGAN, Momentum, Bottom Rebound, TINS BTT, Pola A, Pola B, Keranjang R6) + 5 setup harian skill (breakout 20 hari, bull flag, reclaim MA20, oversold, oversold bounce); 130 saham likuid ≥Rp30 M, P1 2021–2023 (bukti utama) & P2 2024–2026, biaya 0,8%, syarat L1–L6 (CI99 vs acak, per tanggal, tanpa 5 terbaik).
- **Tahap:** T0 kunci aturan → T1 mesin + test → T2 reproduksi R1-B/R4/Pola/R6 (gerbang) → T3 tabel 12 strategi → T4 profil risiko (acak urutan trade) → T5 simulasi jalur harga satu rencana → T6 uji kejujuran peluang (gerbang produk) → T7 laporan → T8 halaman "Rencana Trade" (hanya setelah disetujui).
- **Tidak diubah:** vonis lama S1/S2/S7 dan uji maju Pola A/B, FWD-R6, tanda manual.
- **T0 selesai (3 Des):** amandemen TM1-A1 dikunci sebelum uji. Data beku 2 Des 2026; aturan disalin dari kode (skill `3d0f4ef`). Koreksi: gambaran trailing harian di §5 salah (yang dipakai `simulate_exit` R1-B: trailing kena `low`, stop pakai `close`); Pola A/B mengikuti protokol (jeda 5 hari, boleh tumpang tindih); angka tabel pola lama tidak bisa jadi gerbang karena skripnya tidak tersimpan.
- T1 + T2 selesai (3 Des): snapshot beku 2 Des, mesin `quant/research_tm1/` (11 test). Gerbang reproduksi LULUS semua (S1, S2, S5, S6, S7 cocok dengan riset lama). Ini baru membuktikan mesinnya benar, belum menilai strategi. Berikutnya T3.
- T3 selesai (3 Des): 11 strategi per-trade diuji di saham likuid 2021–Des 2026 setelah biaya 0,8% — **tidak ada yang lolos** L1–L6. Paling tidak buruk: Pola B +0,81%/trade (PF 1,10) dan breakout 20 hari +0,36% (rugi di 2021–23); keduanya tak terbukti beda dari beli acak. Keranjang R6 tetap: Rp18→39,4 jt tapi DD −53,8%, dan di 2024–26 rugi bila 3 saham penyumbang terbesar dibuang. Info saja (bukan aturan): hasil Pola A/B/reclaim lebih baik saat IHSG MA50>MA200. Berikutnya T4.
- T4 selesai (3 Des): profil risiko (amandemen A2 dikunci dulu: acak urutan saja tidak mengubah modal akhir, jadi ditambah ambil-acak 100 trade). Rp18 jt, 25%/trade: 10 dari 11 strategi per-trade median akhirnya di bawah/sekitar modal; terbaik S6 & S8 median Rp18,7 jt (≈ impas) dengan turun terdalam median −43% / −27% dan 5% jalur terburuk −67% / −47%. S7 12 bulan median Rp21,0 jt, peluang rugi 30%, 5% terburuk −40% (titik akhir bulan). Berikutnya T5.
- Eksplorasi trailing (3 Des, atas pertanyaan user, bukan uji terkunci): 60 dari 154 trade yang kena trailing 2% di /trades tetap rugi bersih (puncak hanya +2–5%, jual di puncak −2%, lalu biaya 0,8%). SL rata-rata −4,74% (bukan −3,5%). Dari 1.120 variasi cara jual: trailing sempit dan kunci +3% memperburuk; tahan lebih lama/stop lebar membaik, tapi GABUNGAN tetap kalah dari beli hari acak di saham yang sama. Masalah utamanya di sinyal beli, bukan cara jual.
- T5 selesai (3 Des): time machine satu rencana jadi (`python3 quant/research_tm1/timemachine.py BUMI --stop 7 --target 10 --hari 10`). Di contoh BUMI/DEWA, mayoritas rencana rata net negatif; angkanya sensitif terhadap jendela data. Peluang belum boleh dipercaya sebelum T6 (uji kejujuran).
- T6 selesai (3 Des): **uji kejujuran GAGAL**. Jendela 120 hari (terpilih di 2022–23) di 2024–26 meleset sampai 15,8 poin: saat mesin bilang peluang target 54%, kenyataannya 38%. 750 hari terlihat jujur di 2024–26 tapi tidak di 2022–23, tidak boleh dipilih belakangan. Rata net prediksi positif tidak menandakan untung nyata. Maka halaman Rencana Trade (kalau dibuat) tanpa angka peluang/vonis. Berikutnya T7 laporan.
- **T7 selesai (3 Des) — TM1 ditutup.** Laporan `reports/research_tm1_time_machine_20261203.md`. Kesimpulan: 0 dari 11 strategi per-trade lolos; keranjang R6 satu-satunya keunggulan (DD −53,8%); trailing 2% rugi karena puncak kecil + biaya, bukan solusi digeser; angka peluang time machine gagal uji kejujuran. T8 (halaman Rencana Trade tanpa angka peluang) menunggu persetujuan user.
- **T8 selesai (3 Des):** halaman `/rencana-trade` (plan `docs/research/TM2_PLAN_halaman_rencana_trade.md`): hitung lot dari rugi maksimum (fraksi harga IDX + biaya 0,8%), titik impas, riwayat rencana yang sama, profil strategi TM1, peringatan; **tanpa** angka peluang/vonis; rencana dicatat append-only di `storage/app/rencana_trade/log.jsonl`. Tidak menyentuh tabel `trades` maupun jadwal.

### Status proyek (3 Des 2026): skripsi selesai, beralih ke trading dunia nyata
Dinyatakan user. Ditulis juga di `CLAUDE.md`. Standar bukti tidak diturunkan; belum ada strategi yang terbukti untuk uang asli.

### Data latih disegarkan lagi + pengaman model BUMI/DEWA dibetulkan (3 Des 2026)

**Penyebab macet 30 Agu - 3 Des:** `prediction:refresh-price-history` dan dua latih ulang hanya punya satu slot per
minggu; laptop mati/tidur di jam itu = terlewat tanpa susulan (log launchd: jalan terakhir 30 Agu). Saat jalan 30 Agu,
IHSG juga dilewati (`missing_price_values`); pada 3 Des datanya bersih.

**Perbaikan:** ketiganya dicek tiap jam dengan `--if-stale` (menit 00 / 20 / 40), jalan sekali per pekan mulai Minggu
01:00 WIB (`WeeklyRunMarker`, penanda di `storage/app/weekly_markers/`). Latih ulang menunggu data latih pekan itu segar;
percobaan gagal diulang setelah 6 jam (data) / 24 jam (model). Bar hari berjalan sebelum 16:30 tidak masuk data latih.

**Pengaman BUMI/DEWA ternyata tidak pernah bekerja:** yang dibandingkan `research_summary`, konstanta di skrip latih
(lama = baru selamanya, selalu "promoted"). Sekarang memakai skor walk-forward baru milik algoritma produksi, dan model
ditolak bila: tak ada skor baru, tidak mengalahkan tebakan acak, atau turun > 0,05. Ini pengetatan, bukan pelonggaran.

**Hasil (data sampai 3 Des 2026, macro-F1):**

| Model | Lama | Baru | Keputusan |
|---|---|---|---|
| V6A teknikal | 0,3701 | 0,3724 | diganti (tanpa gerbang: metode uji berubah, kini ada purge 5 hari) |
| V6B + sentimen | 0,3457 | 0,3491 | diganti (sama); akurasi arah 40,5% -> 39,8% |
| BUMI | 0,3742 | 0,3313 | ditolak: di bawah tebakan acak 0,3376 |
| DEWA regime | 0,5751 | 0,5112 | ditolak: turun 0,064 |
| DEWA teknikal (GB) | - | - | ditolak: algoritmanya tidak ada di evaluasi ulang |

Catatan jujur: V6A/V6B praktis sama lemahnya (akurasi arah sekitar 40%, tiga kelas). Model BUMI/DEWA yang terpasang
masih versi 21 Juli; pada data baru, algoritma BUMI tidak lebih baik dari acak, jadi prediksinya jangan dipakai.
Utang: evaluasi ulang untuk gradient boosting DEWA belum ada, jadi model itu tidak akan pernah diganti sampai dibuat.
Server prediksi (port 8001) dulu memuat model hanya saat start; kini memuat ulang sendiri bila berkas model berubah.
Cadangan sebelum perubahan: `storage/app/backup_data_latih_20261203/` (tidak ikut git).

### Uji maju B-S8: Pola B dengan stop 8% — DIPASANG (3 Des 2026)

- Disetujui user. Protokol dikunci sebelum sinyal pertama: `docs/research/FORWARD_PATTERN_B_STOP_PROTOCOL.md`.
- Aturan: sinyal Pola B (sama dengan uji Pola B), mulai hari sinyal 4 Des; beli close besok; jual bila close <= 92%
  harga beli, atau close hari ke-20; biaya 0,8%. Tanpa trailing stop.
- Uji Pola B yang berjalan sudah tanpa trailing stop dan tanpa stop; satu-satunya hal baru di B-S8 adalah stop 8%.
- Data lama (reproduksi dengan skrip baru): stop 8% n=1394, +1,64%/trade, PF 1,26; tanpa stop n=1382, +0,81%, PF 1,10.
  **Terbaik dari 224 variasi** (rata-rata semua variasi Pola B +0,01%), jadi belum bukti.
- Jalan di `research:forward-basket` (18:30 WIB), `quant/forward_basket/run_patterns_stop.py`, log
  `storage/app/forward_patterns_stop/log.jsonl`; tidak masuk /trades, tanpa order/Telegram.
- Evaluasi: 40 pasangan trade selesai (stop vs tanpa stop) atau 3 Des 2027; syarat P1-P4 di protokol.
- Test: 7 pytest baru; `php artisan test` 745 lulus. Aturan uji maju lain tidak diubah.
- Tampilan (3 Des, disetujui user): kotak "Uji B-S8" di `/trades` (`ForwardStopTestService`, `config/forward_stop_test.php`, `trades/partials/forward-stop-test`): jumlah pasangan, posisi berjalan + level stop, sinyal menunggu; rata-rata ditahan sampai 40 pasangan; label "bukan saran beli". Aturan uji tidak berubah. `php artisan test` 748 lulus.

### UI1 F0 — halaman login baru (4 Des 2026)
Selesai (Codex, dicek Claude). Rincian di `docs/UI1_PLAN_tampilan_terminal_trading.md` bagian Log. Berikutnya F1 (menu dan bar atas).

### UI1 F1 — menu berkelompok dan jam bursa (4 Des 2026)
Selesai (Codex, dicek Claude). Jam bursa di web sebelumnya salah (sesi 2 dianggap tutup 15.00); sekarang satu fungsi `resources/js/market-session.js`, dites dengan `node --test tests/js/market-session.test.js`.

### GEMINI.md diperbarui (4 Des 2026, disetujui user)
Klaim lama (win rate/profit factor tinggi, grade A+ dengan ukuran posisi, trailing "optimal") dicabut dari `GEMINI.md` dan `laravel-app/GEMINI.md`; diganti status proyek, aturan bukti, dan larangan untuk agen. Salinan lama versi root: `../GEMINI.lama-20261204.txt` (di luar git).

### UI1 F2 — komponen seragam (5 Des 2026)
Selesai (Antigravity, dicek Claude). Rincian di bagian Log `docs/UI1_PLAN_tampilan_terminal_trading.md`.

### PRED1 T1–T7 diaudit (7 Des 2026)
Dikerjakan Codex, diaudit Claude: `reports/pred1_audit.md`. Tebakan harian kini dicatat (`storage/app/prediction_log/`), evaluasi resmi setelah 60 hari bursa. Peringatan gejolak (P2) **gagal** gerbang di 2025 dan 2026, tidak dipasang. Akurasi saham non-resmi lulus tipis (6/8 fold, dua terbaru negatif). T3 (tampilan) belum di-commit karena dua temuan. T8 belum dijalankan.


### Penjadwal ganda dimatikan (7 Des 2026, disetujui user)
`schedule:run` selama ini dipanggil cron dan LaunchAgent `com.luthfimirza.sentimena.scheduler`; job latar yang dimulai launchd ikut mati dan kuncinya tertinggal. Agent dimatikan (plist disimpan berakhiran `.disabled-20261207`), tinggal cron. Kunci tertinggal dihapus dengan `php artisan schedule:clear-cache`.

### PRED1 selesai: peringkat relatif TIDAK LULUS (8 Des 2026)
Uji akhir 2023–2026 (46 periode, 460 posisi, biaya 0,8%): model +75,9% vs universe −9,4%, momentum polos −4,6%, IHSG −22,5%. Gagal G1 (CI95 kelebihan −0,35% s.d. +3,52% memuat nol), G3 (unggul atas momentum hanya 2 dari 4 tahun), G6 (drawdown harian −37,8% > 35%). Tanpa 3 periode terbaik hasilnya −9,4%; ada bias saham yang bertahan. **Riset arah berbasis harga/volume ditutup**; jangan ulangi dengan setelan lain pada data yang sama. T3 (label tampilan netral) juga selesai. Rincian: `reports/pred1_T8.md`, `reports/pred1_audit.md`.

### Panel status pencatat di Dashboard (8 Des 2026)
`RecorderStatusService` menilai dari data yang ada (bukan "job pernah jalan"): penjadwal, harga harian, arsip intraday 15m/5m, ringkasan IDX resmi, tebakan harian, keranjang, pola, uji stop, berita. Merah bila tertinggal hari bursa, kuning bila bolong atau mungkin libur; hasil disimpan 5 menit. Tidak ada pesan Telegram. Temuan pertama: ringkasan IDX 7 Des gagal diambil (HTTP 403 dari IDX); job susulan `idx:fetch-daily-summary --recover` jalan 08:30, cadangan manual `--file=`.

### HG1 grid backtest 1 jam: TIDAK LOLOS (8 Des 2026)
Ide user "coba banyak kemungkinan di setiap bar" diuji dengan aturan dikunci: 20 saham likuid, bar 1 jam Yahoo Nov 2023–Des 2026, 360 kombinasi (long/short × 5 pemicu × 4 target × 3 stop × 3 lama pegang), periode A pilih / B uji, biaya 0,8%. Setelah biaya 0/360 positif di A maupun B; terbaik sebelum biaya cuma +0,4%/trade. Satu-satunya pola konsisten: setelah turun ≥2% harga cenderung lanjut turun (short untung kotor, long "beli saat turun" terburuk) — dipakai sebagai rem, bukan sinyal. Rincian `quant/research_hg1/LAPORAN.md`. Jangan ulangi dengan grid lebih besar di data yang sama.

### Broker summary / orderbook: DITUNDA (8 Des 2026)
Tidak ada sumber gratis broker summary historis per saham yang bisa diunduh (Stockbit tanpa tombol ekspor; statistik IDX hanya total per broker). Orderbook historis tidak tersedia. User memutuskan tunda; tidak ada scraping akun Stockbit tanpa izin tertulis. Bila dibuka lagi: data dari izin/ekspor Stockbit atau vendor, lalu uji gaya HG1 (aturan dikunci, A/B, acak, biaya 0,8%).

### IDX 403 = tantangan Cloudflare; jalur manual lewat inbox (8 Des 2026)
Sejak ±7 Des seluruh idx.co.id (termasuk beranda) membalas 403 `cf-mitigated: challenge` ("Just a moment...") ke klien otomatis; impersonasi curl_cffi tidak lagi lolos. Sengaja TIDAK dibuat pembobol tantangan. Perbaikan: scraper langsung berhenti dengan pesan jelas; `idx:fetch-daily-summary` (termasuk job 08:30 --recover) kini memuat semua `storage/app/idx_inbox/*.json` lalu memindahkannya ke processed/ (atau failed/); `--file` menerima folder; saat gagal, command mencetak tautan JSON per tanggal yang hilang. User membuka tautan di browser, simpan sebagai YYYYMMDD.json ke inbox. 7 Des masih bolong (hanya yahoo_live_sync, tanpa data asing).

## SC0 — Fondasi 950+ saham (2026-12-08, SELESAI & ditulis ke DB)
- stocks 132 → 967 (835 baru, `is_active=false`); stock_prices +378.877 bar `source='sc0_backfill'` (harga disesuaikan split); duplikat 0.
- Gerbang di DB: 1a (965 kode) 93,26% GAGAL; 1b (aktif 60 hari & tercatat ≥1 tahun, disetujui user) 99,16% lulus; selisih close setelah split 99,87% lulus.
- Tidak ditulis: 14 kode karantina (AHAP AMFG BMAS BNBR BUVA COCO ELPI ENRG FORU PADI PEGE PPGL SINI VKTR) dan 47 kode tanpa data Yahoo.
- Saham nonaktif belum diperbarui harian; SC1 harus memakai `idx_daily_summaries` atau menambah pembaruan EOD.
- Backup pra-tulis: `storage/app/sc0/backup_pre_sc0_20261208.sql.gz`. Batalkan: hapus baris `source='sc0_backfill'` dan stocks nonaktif baru.

## SC1 — Screener fundamental (2026-12-08, ditulis ke DB)
- Halaman `/screener`; fundamental 967 saham dari yfinance (PER 521, PBV 870, ROE 751, DER 759 terisi; sisanya NULL).
- EPS/PER/ROE yang saling bertentangan disembunyikan (`eps_roe_inconsistent`). `sector` lama tidak diubah (pakai `screener_sector`).
- Dicocokkan user: BBCA, TLKM, ASII, ADRO, BUMI. Gerbang "20 saham vs laporan resmi" baru terpenuhi sebagian (5).
- Belum diperbaiki: `stocks:sync-fundamentals` menyimpan book_value_per_share emiten USD dalam dolar; fundamental SC1 belum terjadwal.
- Backup: `storage/app/sc1/backup_pre_sc1_20261208.sql.gz`.

## SC2 — Rapor Akurasi /rapor (2026-12-08, ditulis & dijadwalkan)
- 162 pick tercatat (104 forward, 58 BSJP tidak terverifikasi), rantai hash valid. Jadwal: collect 08:45 & 19:00, evaluate 19:15.
- Awal (5 hari, net 0,8%): self_radar -6,41% (vs acak -0,43 pp, n=69); BSJP forward n=6; pola A/B menunggu. Radar tidak lebih baik dari acak.
- Batasan: aturan ukur seragam (bukan aturan keluar asli); hapus baris paling akhir tidak terdeteksi rantai hash.

## SC3 — Efek berita /berita-efek (2026-12-08)
- Event study 3.632 kejadian: 0 efek pasca-berita terbukti; hasil sesudah berita positif tidak lebih baik dari tanggal acak. Harga cenderung sudah naik 3 hari sebelum berita positif (+1,44%, belum diuji dengan placebo).
- Bug bootstrap (selang lebar 0) diperbaiki sebelum dilaporkan. Jadwal mingguan belum dipasang.

### OD1 — dibanting saat buka lalu jual sore (11 Des 2026): TIDAK LAYAK
6 varian dikunci dulu, data 1/5 menit dan harian 5 tahun. Antre -2%/-3% dari harga buka rugi bahkan sebelum biaya (BUMI -2%: 454 kejadian, -0,78% kotor, menang 22%). Rincian: `quant/research_od1/LAPORAN.md`.

### OD2 — time machine titik termurah/termahal harian (11 Des 2026): TIDAK LOLOS
108 aturan (RSI/VWAP/volume, jual tutup/+3%/+5%) dipilih di 9 Sep–22 Okt, diuji 23 Okt–10 Des. Terbaik +0,61% -> -0,63%/trade. Rentang BUMI >=5% pada 49% hari, tapi naik >=5% dari buka cuma 16%. Rincian `quant/research_od2/LAPORAN.md`.

### UI1 F2b — klaim lama dan ajakan beli dibersihkan (11 Des 2026)
Selesai (Codex, dicek Claude). Rincian di bagian Log `docs/UI1_PLAN_tampilan_terminal_trading.md`.

### UI1 F3 — halaman satu saham (11 Des 2026)
Selesai. `/stocks/{code}` kini layar tiga kolom; rincian di bagian Log `docs/UI1_PLAN_tampilan_terminal_trading.md`.

### UI1 R1 — Papan Uji Maju (11 Des 2026)
Selesai. Halaman `/uji-maju`; aturan uji tidak berubah. Rincian di bagian Log `docs/UI1_PLAN_tampilan_terminal_trading.md`.

### UI1 F4 — watchlist tabel (11 Des 2026)
Selesai. Rincian di bagian Log `docs/UI1_PLAN_tampilan_terminal_trading.md`.

### UI1 F6 dan penutupan rencana UI (14 Des 2026)
F0–F6, R1, R2 selesai. Rincian di bagian Log `docs/UI1_PLAN_tampilan_terminal_trading.md`.

### Entri trade: catat dari rencana dan peringatan stop/target (14 Des 2026)
- `/rencana-trade` punya tombol "Catat sebagai trade" (hasil dan riwayat) yang membuka form `/trades` terisi. Tidak menyimpan sendiri.
- `trades:alert-real-positions` (tiap 5 menit, 09.00–16.30 hari kerja): pesan Telegram saat posisi riil terbuka menyentuh `stop_loss`/`target_1` trade, sekali per tingkat harga. Hanya bar 5 menit sesudah trade dicatat; tidak menutup trade dan tidak mengirim order. Harga Yahoo tertunda; bila laptop mati, pesan menyusul saat menyala.
- Perbaikan menyusul: porsi sektor di `/trades` dinilai terhadap modal; "Lot Disarankan" memakai rumus Rencana Trade (biaya 0,8%, fraksi harga, batas modal) -- sebelumnya menyarankan lot lebih besar dari batas rugi.
- Batas risiko gabungan di `/rencana-trade` (14 Des 2026): maks posisi riil terbuka dan batas rugi per pekan (Senin-Minggu WIB), per user (`risk_limits_user_{id}` di system_settings). Rugi pekan = rugi terealisasi trade riil + rugi bila semua posisi terbuka kena stop (tanpa stop = rugi penuh). Hanya peringatan, tidak memblokir. `RiskLimitService`.

### MACD1 — uji SUPER MACD IDX Swing harian (15 Des 2026): TIDAK LAYAK
Aturan dikunci sebelum uji (`quant/research_macd1/ATURAN_TERKUNCI.md`). Tanda BUY lalu keluar di EXIT, biaya 0,8%: P1 +0,10% (n=284), P2 -0,18% (n=360, PF 0,94), P3 +0,23% (n=220); menang 30-35%, median -2..-2,6%; kalah dari masuk acak (persentil 34-38). V-RAW tampak positif tetapi bias penyintas, bukan temuan. Rincian `quant/research_macd1/LAPORAN.md`.
- `php artisan idx:import-downloads` (15 Des 2026): file ringkasan IDX yang disimpan dari browser (Cmd+S, nama bebas) di ~/Downloads dikenali dari isinya, dinamai YYYYMMDD.json di inbox, dimuat ke database, dan dihapus dari Downloads. Unduhan tetap manual karena Cloudflare; file lain tidak disentuh.

## 25 Des 2026 — Berita salah tautan & uji NA1
Kode kata biasa (PADA, EMAS, KOTA, ...) dulu menautkan ~22% berita ke saham salah; pencocokan diperbaiki, baris lama
belum diubah. NA1 (lonjakan / positif / negatif, hold 5 hari) TIDAK LULUS. Rincian: `reports/research_news_20261225.md`.

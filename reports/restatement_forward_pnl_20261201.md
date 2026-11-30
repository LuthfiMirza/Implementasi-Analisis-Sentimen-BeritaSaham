# Laporan Hitung Ulang (Restatement) P&L Forward Jujur — Fase R2-B

> **Tanggal**: 30 November 2026 (target acuan laporan: `2026-12-01`)
> **Plan Acuan**: [`docs/research/R2_PLAN_perbaikan_exit_restatement_r1b.md`](../docs/research/R2_PLAN_perbaikan_exit_restatement_r1b.md) (Tahap B)
> **Audit Rujukan**: [`reports/audit_r1_dan_pnl_forward_20261130.md`](audit_r1_dan_pnl_forward_20261130.md)
> **Mesin Evaluasi**: `quant/drawdown_bounce_tracker/exit_engine.py::evaluate_exit` (identik dengan mesin live Tahap A, dipanggil lewat `php artisan trades:restate-honest-pnl --write`)
> **Integritas Data**: Kolom lama (`exit_price`, `pnl_percent`, `pnl_total`, `result`, `exit_date`) **tidak ditimpa**. Trade riil (`is_real = 1`, `n = 6`) dan trade simulasi backtest (`notes LIKE 'SIMULASI%'`, `n = 370`) **tidak disentuh**.

---

## 1. Ringkasan Eksekutif & Keputusan Desain

1. **Cakupan Restatement**: Seluruh **263** trade paper forward tertutup (`status = 'closed' AND is_real = 0 AND (notes IS NULL OR notes NOT LIKE 'SIMULASI%')`):
   - **248 trade** berhasil dihitung ulang secara kronologis pada bar 15 menit asli (`honest_method = 'exit_engine_v1_15m'`, biaya round-trip `0,8%`).
   - **12 trade** sebelum data bar 15 menit tersedia (`entry_date < 2026-08-26`: `3` `gabungan`, `9` `momentum`) ditandai `honest_method = 'no_15m_data'` dengan kolom angka dibiarkan `NULL` (tidak mengarang dari bar harian).
   - **3 trade** `ENRG` (`#736`, `#737`, `#738`, entry `29 Sep – 1 Okt 2026`) ditandai `honest_method = 'price_scale_mismatch'` dengan kolom angka `NULL` karena ditemukan perbedaan skala aksi korporasi `1,3542×` (ex-date `2026-10-05`) antara `trades.entry_price` yang sudah disesuaikan Yahoo (`978,41–1041,18`) dan `intraday_prices` yang tersimpan sebelum penyesuaian (`1325–1410`).
   - **BSJP**: tidak ada trade paper (`is_real = 0`) bertipe `bsjp` di tabel `trades` (hanya `1` trade riil `is_real = 1` yang sengaja tidak disentuh; pelacakan BSJP berada di tabel terpisah `bsjp_trade_logs`).
2. **Keputusan `max_hold_days`**: Di sistem live, tidak ada satu pun trade forward yang ditutup oleh `time_target` (`0` baris). Saat dibandingkan `--max-hold-days=10` vs tanpa batas (`--max-hold-days=0`) pada seluruh 263 trade, **hasilnya 100% identik** — seluruh trade 15m selalu menyentuh `stop_loss` atau `trailing_stop` sebelum hari bursa ke-10. Dipakai `max_hold_days = 10` sebagai *safe cap* standar replay.
3. **Hasil Utama**: Setelah dihitung jujur kronologis dan dipotong biaya `0,8%`, **3 dari 4 strategi forward bernilai negatif (`PF < 1,0`)**:
   - `gabungan`: **`−0,74%`/trade net** (`WR 39,1%`, `PF 0,67`, `n = 207`) vs klaim lama `+2,46%` (`PF 2,98`).
   - `bottom_rebound`: **`−1,15%`/trade net** (`WR 41,2%`, `PF 0,47`, `n = 17`) vs klaim lama `+0,76%` (`PF 1,45`).
   - `bottom_to_top`: **`−1,69%`/trade net** (`WR 20,0%`, `PF 0,26`, `n = 10`) vs klaim lama `+0,72%` (`PF 1,64`).
   - `momentum`: **`+2,52%`/trade net** (`WR 85,7%`, `PF 23,04`, `n = 14`) — **catatan kritis**: sampel sangat kecil (`n = 14`, `9` lainnya tanpa 15m) dan seluruhnya terjadi pada periode bullish Sep–awal Okt 2026 sebelum crash; belum cukup untuk menjadi dasar modal riil.
4. **Sanity Check Wajib vs Audit (`reports/audit_r1_dan_pnl_forward_20261130.md`)**:
   - Audit sebelumnya melaporkan `gabungan` jujur `+0,49%` kotor / `−0,31%` net.
   - Sebelum menambahkan guard skala aksi korporasi `ENRG #736/#737/#738`, `restate_honest_pnl.py` juga menghasilkan angka sangat dekat: **`+0,58%` kotor / `−0,22%` net** (`n = 210`).
   - Pemeriksaan 10 selisih terbesar membongkar bahwa 3 trade `ENRG` tersebut menyumbang `+110,9 pp` profit semu (`+39,5%`, `+36,9%`, `+34,5%`) akibat perbedaan skala `1,3542×` pra-ex-date `2026-10-05`. Setelah 3 trade tersebut dikeluarkan secara jujur ke `price_scale_mismatch`, rata-rata jujur `gabungan` turun lebih jauh ke **`+0,06%` kotor / `−0,74%` net** (`n = 207`). Kesimpulan bisnis tetap sama dan makin kuat: **Challenge Rp18 juta tetap ditunda**.

---

## 2. Tabel Perbandingan Per Strategi (Lama vs Jujur Kotor vs Jujur Net)

*Dihitung pada himpunan trade forward paper yang memiliki bar 15 menit bersih (`honest_method = 'exit_engine_v1_15m'`). Biaya round-trip = `0,8%`.*

| Strategi | Total | 15m Valid | Excluded (`no_15m` / `skala`) | Lama Avg | Lama WR | Lama PF | Jujur Kotor Avg | Jujur Kotor WR | Jujur Kotor PF | Jujur Net Avg (−0,8%) | Jujur Net WR | Jujur Net PF | Berubah Arah (Net / Kotor) |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| **gabungan** | 213 | 207 | 3 / 3 | +2,46% | 56,0% | 2,98 | **+0,06%** | 46,4% | 1,03 | **−0,74%** | 39,1% | 0,67 | 53 / 44 |
| **bottom_rebound** | 17 | 17 | 0 / 0 | +0,76% | 47,1% | 1,45 | **−0,35%** | 47,1% | 0,80 | **−1,15%** | 41,2% | 0,47 | 5 / 6 |
| **bottom_to_top** | 10 | 10 | 0 / 0 | +0,72% | 60,0% | 1,64 | **−0,89%** | 30,0% | 0,47 | **−1,69%** | 20,0% | 0,26 | 4 / 3 |
| **momentum** | 23 | 14 | 9 / 0 | +5,61% | 85,7% | 15,22 | **+3,32%** | 85,7% | ∞ | **+2,52%** | 85,7% | 23,04 | 2 / 2 |
| **TOTAL FORWARD** | **263** | **248** | **12 / 3** | **+2,45%** | **57,3%** | **3,01** | **+0,17%** | **48,0%** | **1,10** | **−0,63%** | **41,1%** | **0,71** | **64 / 55** |

---

## 3. 10 Selisih Terbesar (Jujur Kotor vs Tercatat Lama)

| # | Trade ID | Ticker | Strategi | Entry | Tercatat Lama (Exit / Hasil / PnL) | Jujur 15m Kronologis (Exit / Hasil / Kotor / Net) | Selisih (Kotor − Lama) |
|---:|---:|---|---|---|---|---|---:|
| 1 | #865 | PTRO | gabungan | 2026-11-06 @ 2.010 | 2026-11-10 @ 2.489,20 (`trailing_stop`, **+23,84%**) | 2026-11-09 09:00 @ 1.950 (`trailing_stop`, **−2,98%** / −3,79%) | **−26,82 pp** |
| 2 | #759 | BRPT | gabungan | 2026-10-19 @ 1.195 | 2026-10-27 @ 1.479,80 (`trailing_stop`, **+23,83%**) | 2026-10-20 09:00 @ 1.185 (`trailing_stop`, **−0,84%** / −1,64%) | **−24,67 pp** |
| 3 | #820 | INET | gabungan | 2026-10-30 @ 150 | 2026-11-02 @ 144,75 (`stop_loss`, **−3,50%**) | 2026-11-02 11:00 @ 174 (`trailing_stop`, **+16,00%** / +15,20%) | **+19,50 pp** |
| 4 | #920 | BRPT | gabungan | 2026-11-20 @ 625 | 2026-11-24 @ 739,90 (`trailing_stop`, **+18,38%**) | 2026-11-23 09:00 @ 630 (`trailing_stop`, **+0,80%** / +0,00%) | **−17,58 pp** |
| 5 | #777 | INET | gabungan | 2026-10-19 @ 174 | 2026-10-27 @ 199,92 (`trailing_stop`, **+14,90%**) | 2026-10-20 09:15 @ 172 (`trailing_stop`, **−1,15%** / −1,95%) | **−16,05 pp** |
| 6 | #918 | DEWA | gabungan | 2026-11-20 @ 220 | 2026-11-24 @ 252,84 (`trailing_stop`, **+14,93%**) | 2026-11-23 09:00 @ 218 (`trailing_stop`, **−0,91%** / −1,71%) | **−15,84 pp** |
| 7 | #872 | RAJA | gabungan | 2026-11-09 @ 378 | 2026-11-10 @ 444,92 (`trailing_stop`, **+17,70%**) | 2026-11-10 09:15 @ 386 (`trailing_stop`, **+2,12%** / +1,32%) | **−15,58 pp** |
| 8 | #871 | RAJA | gabungan | 2026-11-06 @ 392 | 2026-11-10 @ 444,92 (`trailing_stop`, **+13,50%**) | 2026-11-09 09:00 @ 384 (`trailing_stop`, **−2,04%** / −2,84%) | **−15,54 pp** |
| 9 | #754 | BUMI | gabungan | 2026-10-19 @ 125 | 2026-10-27 @ 143,08 (`trailing_stop`, **+14,46%**) | 2026-10-20 09:00 @ 126 (`trailing_stop`, **+0,80%** / +0,00%) | **−13,66 pp** |
| 10 | #923 | PTRO | gabungan | 2026-11-20 @ 2.190 | 2026-11-24 @ 2.489,20 (`trailing_stop`, **+13,66%**) | 2026-11-23 09:00 @ 2.200 (`trailing_stop`, **+0,46%** / −0,34%) | **−13,20 pp** |

*Catatan kasus `BRPT #759`: pada bar `2026-10-20 09:00` (`Open=1.195, High=1.225, Close=1.185` — tutup pukul 09:15 WIB), puncak `1.225` (`+2,51% ≥ +2,0%`) sudah mengaktifkan trailing stop dan `Close = 1.185` mundur `3,27% ≥ 2,0%`, sehingga sesuai spesifikasi Plan R2 §A.2 posisi keluar di bar `09:00` @ `1.185` (`−0,84%` kotor / `−1,64%` net), bukan `1.479,80` (`+23,83%`) pada 27 Okt.*

---

## 4. Ringkasan Sinyal Dilewati (`skipped_signals`) & Hasil Jujur 15m

Hasil backfill dari `tracker.sqlite3` (sejak `2026-08-12`, `reason = 'other'`, `detail = 'backfill: alasan pasti tidak tercatat'`) menghasilkan **83 sinyal dilewati**, lalu dievaluasi ulang dengan `exit_engine.evaluate_exit` yang sama:

| Strategi | Total Dilewati | 15m Valid | Jujur Kotor Avg | WR Kotor | Jujur Net Avg (−0,8%) | WR Net |
|---|---:|---:|---:|---:|---:|---:|
| **gabungan** | 69 | 68 | **−2,27%** | 27,9% | **−3,07%** | 20,6% |
| **momentum** | 10 | 10 | **−1,63%** | 40,0% | **−2,43%** | 40,0% |
| **bottom_to_top** | 2 | 2 | **−3,37%** | 0,0% | **−4,17%** | 0,0% |
| **bottom_rebound** | 2 | 1 | **−4,35%** | 0,0% | **−5,15%** | 0,0% |
| **TOTAL DILEWATI** | **83** | **81** | **−2,24%** | **28,4%** | **−3,04%** | **22,2%** |

Konfirmasi konsisten dengan Audit §5: sinyal-sinyal yang dilewati (mayoritas terpotong batas 3 posisi serentak saat crash Oktober) memang jauh lebih rugi (`−3,04%` net) dibanding trade yang dibuka (`−0,63%` net), namun **keduanya sama-sama merugi setelah biaya `0,8%`**.

---

## 5. Cara Verifikasi Ulang

```bash
cd "/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app"
php artisan trades:restate-honest-pnl --dry-run
python3 -m pytest quant/drawdown_bounce_tracker/ -v
php artisan test tests/Feature/RestateHonestPnlCommandTest.php
```

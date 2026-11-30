# Research R1 / R1-B — Uji GABUNGAN 2021–2025 (Akun Rp18 Juta)

Implementasi read-only dari plan `docs/research/R1_PLAN_gabungan_oos_2021_2025.md` (termasuk Amandemen R1-B A1–A4) dan `docs/research/R3_PLAN_ui_enrg_r1b.md` §3.
Seluruh script di folder ini **tidak mengubah** kode produksi, tabel MySQL, scheduler, atau mengirim Telegram.

## Status Eksekusi

- **R1 awal (`6c57f50`):** Berhenti di gerbang kalibrasi §6.1 karena data `trades.pnl_percent` lama mengandung bug *hindsight peak* & *nominal fill*. Lihat [`reports/research_r1_gabungan_oos_2021_2025.md`](../../reports/research_r1_gabungan_oos_2021_2025.md).
- **R1-B (30 Nov 2026):** Kalibrasi A1/A2 terhadap ground truth 15m `exit_engine.evaluate_exit` **LULUS** (`D-close` terpilih sebagai `E-main`: `corr = 0,6171`, `mean_diff = −0,260 pp`, `sign = 74,07%`), dan uji penuh OOS 2021–2025 selesai dengan vonis **`TIDAK LAYAK`** (`0/6` hipotesis H1–H6 lulus; U1 `−85,55%` PF `0,74`; U2 `−54,00%` PF `0,85`). Lihat [`reports/research_r1b_gabungan_oos_2021_2025.md`](../../reports/research_r1b_gabungan_oos_2021_2025.md).

## Struktur File

- `price_adjustments.json` — Daftar 11 aturan penyesuaian skala aksi korporasi (Tahap 2) yang hanya diterapkan pada salinan cache riset.
- `load_data.py` — Ekspor read-only `stock_prices` (`source='yahoo_history_incremental'`), `IHSG.csv` + `^JKSE`, penerapan `price_adjustments.json`, dan audit kualitas data termasuk `|ret| >= 15%`.
- `rules.py` — Fungsi murni indikator, trigger, entry `t+1`, exit harian (`D-low`, `D-close`, `D-mid`; `E-main`, `E-notime`, `E-optimistic`), `apply_max_concurrent_cap`, dan episode grouping.
- `portfolio.py` — Simulator akun Rp18 jt (`3 slot × Rp6 jt`, lot 100 lembar, 1 posisi/ticker, biaya 0,8% round-trip, metrik §6.4).
- `benchmarks.py` — Pembanding IHSG, beli-diamkan (jendela sama & 10 hari), serta entry acak `200×`/trade + bootstrap `10.000×` (seed `20261201`).
- `calibrate.py` — Kalibrasi R1-B (A1/A2) memanggil `quant/drawdown_bounce_tracker/exit_engine.py::evaluate_exit` langsung (sanity check `0,0000 pp` terhadap `trades.honest_pnl_percent`).
- `run_r1b.py` — Runner uji utama 2021–2025 (U1, U2, U1+U2, varian batas, pembanding, grid sensitivitas §7, vonis H1–H6, grafik PNG).
- `test_rules.py` — Unit test (`10` test mencakup R1 + A1/A2/A3).

## Cara Reproduksi

```bash
cd "/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app"

# 1. Ekspor cache & audit kualitas data (termasuk |ret| >= 15%)
python3 quant/research_r1/load_data.py

# 2. Jalankan unit test simulator
python3 -m pytest quant/research_r1/ -v

# 3. Jalankan gerbang kalibrasi R1-B (A1/A2)
python3 quant/research_r1/calibrate.py

# 4. Jalankan uji utama OOS 2021-2025, pembanding, sensitivitas, & grafik
python3 quant/research_r1/run_r1b.py
```

Output tersimpan di `output/research_r1/`:
- `calibration_r1b_summary.json`, `calibration_r1b_top20_diffs.csv`
- `r1b_summary.json`, `r1b_sensitivity_u1.csv`, `r1b_trades_u1.csv`, `r1b_trades_u2.csv`
- `r1b_equity_u1.png`, `r1b_equity_u2.png`
- `data_quality_audit.json`, `data_quality_per_ticker.csv`

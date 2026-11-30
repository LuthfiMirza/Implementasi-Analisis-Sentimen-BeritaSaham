# Research R1 — Uji GABUNGAN 2021–2025 (Akun Rp18 Juta)

Implementasi read-only dari plan `docs/research/R1_PLAN_gabungan_oos_2021_2025.md`.
Seluruh script di folder ini **tidak mengubah** kode produksi, tabel MySQL, scheduler, atau mengirim Telegram.

## Status Eksekusi

**BERHENTI DI GERBANG KALIBRASI (§6.1)** sesuai aturan §6.1 & §10 Plan R1 — uji 2021–2025 (`run_r1.py` / `benchmarks.py`) sengaja belum dijalankan karena kalibrasi gagal dan membongkar masalah integritas pada data forward DB `trades` serta keterbatasan bar harian terhadap stop-loss 15 menit.

Lihat laporan lengkap: [`reports/research_r1_gabungan_oos_2021_2025.md`](../../reports/research_r1_gabungan_oos_2021_2025.md).

## Struktur File

- `load_data.py` — Ekspor read-only `stock_prices` (`source='yahoo_history_incremental'`), `IHSG.csv` + `^JKSE`, dan trade forward `trades` ke `cache/` (di-gitignore), plus audit kualitas data & penyesuaian cache (§3.4).
- `rules.py` — Fungsi murni indikator, trigger, entry `t+1`, exit harian (`E-main`, `E-notime`, `E-optimistic`), dan episode grouping (§5).
- `portfolio.py` — Simulator akun Rp18 jt (`3 slot x Rp6 jt`, lot 100 lembar, 1 posisi/ticker, biaya 0,8% round-trip, metrik §6.4).
- `calibrate.py` — Kalibrasi §6.1 terhadap 214 trade forward DB + audit forensik 15 menit (`intraday_prices`) & `tracker.sqlite3`.
- `test_rules.py` — Unit test wajib (§9) untuk `rules.py` & `portfolio.py`.

## Cara Reproduksi

```bash
cd "/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app"

# 1. Ekspor cache & audit kualitas data (§3)
python3 quant/research_r1/load_data.py

# 2. Jalankan unit test simulator (§9)
python3 -m pytest quant/research_r1/test_rules.py -v

# 3. Jalankan gerbang kalibrasi (§6.1) — keluar dengan exit code 2 jika GAGAL
python3 quant/research_r1/calibrate.py
```

Output tersimpan di `output/research_r1/`:
- `data_quality_audit.json`, `data_quality_per_ticker.csv`
- `calibration_summary.json`, `calibration_top20_diffs.csv`

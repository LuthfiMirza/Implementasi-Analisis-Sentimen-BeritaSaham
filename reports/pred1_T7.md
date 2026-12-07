# Laporan PRED1 — T7 (P3a: Mesin Peringkat Relatif & Tes Kebocoran — Tanpa Uji Akhir T8)

Tanggal: 7 Des 2026

> **UJI AKHIR 2023–2026 BELUM DIJALANKAN (T8 tetap terkunci menunggu audit).**
> `output/research_pred1/p3_final_test_summary.json` tidak ada; seluruh eksekusi T7 dipotong keras pada `date <= 2022-12-31`.

## 1. File yang Dibuat

- `quant/research_pred1/p3_ranking.py` — mesin peringkat relatif 20 hari sesuai seluruh aturan terkunci §8 & §10 D2:
  - Universe per tanggal `t` (hanya data `≤ t`): median nilai transaksi 60 hari `≥ Rp5 M`, `close_raw ≥ Rp100`, `≥ 252` bar.
  - 19 fitur persis (13 fitur V6A minus `market_regime_bullish`/`regime_duration`, dengan `return_5d_cross_section_rank` lintas universe tanggal `t` dihitung sebelum drop label + `return_60d`, `return_120d`, `return_250d`, `dist_from_high_252d`, `volatility_20d`, `log_median_turnover_60d`). Tanpa fitur lain.
  - Label: posisi persentil return 20 bar ke depan (`close_adj`) lintas universe tanggal `t`, mengecualikan lonjakan harian `> 35%` pada `(t, t+20]`, dihitung per fold hanya atas baris dengan `label_exit_date < test_start`.
  - Model tunggal terkunci: `HistGradientBoostingRegressor(learning_rate=0.05, max_depth=3, max_iter=300, min_samples_leaf=200, random_state=42)`. Tanpa tuning.
  - Latih ulang awal tiap tahun dengan semua data sebelumnya + `purge = 20` hari bursa + verifikasi `label_exit_date < test_start`.
  - Portofolio tiap 20 hari bursa: top 10 skor tertinggi, bobot sama, beli `open_adj(t+1)`, jual `open_adj(t+21)`, lewati saham terkunci ARA pada OHLC mentah (`high == low` dan `open > close(t)`), biaya `0,8%` (`0,4%` beli + `0,4%` jual) hanya untuk porsi yang diganti, kurva ekuitas mark-to-market harian (mulai dari modal awal `1,0`) untuk G6 `≤ 35%`.
  - Pembanding (a) universe sama bobot, (b) 1.000 portofolio acak 10 saham, (c) momentum polos `return_120d`, (d) IHSG; serta gerbang G1–G6 (CI95 bootstrap blok `block_size=3`, `10.000` iterasi; `≥ 3/4` tahun; unggul momentum; persentil `≥ 95`; buang 5 posisi terbaik; drawdown harian `≤ 35%`).
  - Pengunci T8: CLI menolak `--mode final` tanpa flag eksplisit `--run-final-test`.
- `quant/research_pred1/test_p3_ranking.py` — 8 tes unit meliputi spesifikasi 19 fitur & parameter model, filter universe point-in-time, 3 tes kebocoran wajib, pemotongan keras `<= 2022-12-31`, penolakan `--mode final` tanpa `--run-final-test`, skip ARA pada harga mentah (bukan ex-dividen), biaya turnover saja, drawdown harian dari modal awal `1,0`, fallback exit non-lookahead, dan batas G1–G6.
- `output/research_pred1/p3_dev_summary.json` — hasil pengembangan (`2016–2022` saja) & audit 3 tes kebocoran pada data T4 nyata.

## 2. Hasil 3 Tes Kebocoran Wajib (Data Beku T4 `2016–2022`, `hard_max_date = 2022-12-31`)

| # | Tes Kebocoran Wajib (§8) | Hasil | Bukti |
|---|---|---|---|
| 1 | Mengubah harga/volume sesudah `t` (`×2,5` / `×10`) tidak mengubah universe maupun 19 fitur pada `t` | **LULUS** | `probe_date = 2020-06-15`, `same_universe = true`, `max_feature_diff = 0.0` (+ tes unit `test_leakage_1_future_mutation_invariance`) |
| 2 | Label diacak pada data pengembangan (`2016–2022`) → kelebihan mendekati nol | **LULUS** | `mean_period_excess_vs_ew = −0,27%`, CI95 `[−1,14%, +0,59%]` memuat nol, `gates_all_passed = false` (+ tes unit `test_leakage_2_shuffled_labels_synthetic_placebo`) |
| 3 | Jarak purge (`≥ 20` hari bursa) & `label_exit_date < test_start` diperiksa di tiap fold | **LULUS** | `7/7` fold pengembangan terverifikasi `min_purge_gap_trading_days = 20` (+ tes unit `test_leakage_3_purge_20_trading_days_and_dev_hard_truncation`) |

## 3. Ringkasan Diagnostik Pengembangan `2016–2022` (Informasi Saja — Bukan Uji Akhir)

- Cakupan dev: `max_panel_date = 2022-12-30`, `max_ihsg_date = 2022-12-30`, `max_exit_date = 2022-12-27` (`0` tanggal `> 2022-12-31`). `303.390` baris layak lintas `356` emiten, `366` baris label lonjakan `> 35%` dikeluarkan, `85` periode 20 hari (`850` posisi; hanya `1` posisi mengalami lonjakan harian `> 35%` saat dipegang).
- Return total net model (dev): `+148,77%` (rata-rata `+1,37%`/periode, turnover `65,41%`, max DD harian `−68,75%` / akhir periode `−58,39%`).
- Pembanding dev: (a) universe EW `+85,05%`; (b) median 1.000 acak `−8,17%` (model di persentil `99,3`); (c) momentum polos 120 hari `+1.215,59%`; (d) IHSG `+50,99%`.
- Pada dev (tanpa penyetelan parameter apa pun sesuai §8): kelebihan vs (a) `+0,44%`/periode (CI95 `[−0,61%, +1,48%]`, `5/7` tahun positif), kalah dari momentum polos (`−2,32%`/periode, `2/7` tahun), tanpa 5 posisi terbaik `−0,09%`, drawdown harian `−68,75%`.
- **Keterbatasan wajib (§6):** bias bertahan hidup (hanya saham tercatat 2026) dan kesalahan aksi korporasi Yahoo Finance (`366` baris label lonjakan `> 35%` dikeluarkan, tidak diperbaiki tangan).

## 4. Temuan Reviewer & Tester yang Diperbaiki

1. **BLOCKER 1 (kurva MTM harian):** `_compute_daily_mtm_equity` kini menginisialisasi `daily_curve = [1.0]` dan menjaga `close_adj` non-finit/`<= 0`, sehingga penurunan sejak hari pertama tercatat penuh untuk G6.
2. **BLOCKER 2 (non-lookahead exit):** `_resolve_stock_period_execution` tidak lagi membatalkan entri `t+1` berdasarkan data `t+21` yang rusak; fallback berurutan ke `close_adj(t+21)` → `open_adj` valid berikutnya → `close_adj` valid terakhir.
3. **WARNING 1 (rank label per fold):** `target_rank_20d` untuk latih kini dihitung ulang per fold strictly pada baris dengan `reference_date <= train_end` dan `label_exit_date < test_start`.
4. **WARNING 2 & RuntimeWarning:** ditambahkan tes unit `test_leakage_2_shuffled_labels_synthetic_placebo`, tes drawdown Hari-1 & fallback exit, assertion `ci95_low <= 0.0` di placebo audit, serta pembersihan `RuntimeWarning: divide by zero encountered in log`.
5. **Pint lintas T1–T7:** `app/Services/Analytics/BacktestService.php` dirapikan sehingga seluruh `15/15` berkas PHP yang diubah selama T1–T7 lulus `vendor/bin/pint --test`.

## 5. Perintah yang Dijalankan dan Keluarannya

1. `cd laravel-app && python3 -m unittest quant/test_prediction_api.py quant/test_rebuild_yfinance_ohlcv.py quant/test_train_volatile_stock_models.py quant/research_pred1/test_data.py quant/research_pred1/test_eval_non_official_v6a.py quant/research_pred1/test_p2_volatility.py quant/research_pred1/test_p3_ranking.py -v`
   - Exit code: `0` — `Ran 32 tests in 26.329s — OK`
2. `cd laravel-app && python3 quant/research_pred1/p3_ranking.py --mode dev --run-leakage-audit`
   - Exit code: `0` — `all_leakage_tests_passed: true`, `max_panel_date = 2022-12-30`, tanpa warning, tanpa menyentuh `2023–2026`.
3. `cd laravel-app && vendor/bin/pint --test <seluruh 15 file PHP yang diubah T1–T7>`
   - Exit code: `0` — `PASS ... 15 files`
4. `cd laravel-app && php artisan test`
   - Exit code: `0` — `Tests: 770 passed (3962 assertions)`

## 6. Evaluasi "Selesai bila"

| Syarat | Status | Bukti |
|---|---|---|
| Mesin peringkat relatif P3 sesuai seluruh aturan terkunci §8 & D2 | LULUS | `quant/research_pred1/p3_ranking.py` + 8 unit test lulus |
| 3 tes kebocoran wajib (mutasi masa depan, label acak, jarak purge 20 hari) lulus | LULUS | `leakage_audit.all_leakage_tests_passed = true` di `p3_dev_summary.json` + unit test |
| Uji akhir 2023–2026 (T8) BELUM dijalankan & terkunci | LULUS | `output/research_pred1/p3_final_test_summary.json` tidak ada; CLI menolak `--mode final` tanpa `--run-final-test` |

## 7. Yang Belum Diuji

- Uji akhir T8 (`2023–2026`) sengaja **tidak dijalankan** sesuai instruksi; baru boleh dijalankan sekali setelah audit T1–T7 selesai.

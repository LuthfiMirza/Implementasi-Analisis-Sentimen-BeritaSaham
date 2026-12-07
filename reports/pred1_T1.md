# Laporan PRED1 — T1 (P0: Pencatat dan Penilai Tebakan Harian)

Tanggal: 7 Des 2026

## 1. File yang Diubah / Dibuat

**Baru:**
- `docs/research/FORWARD_PREDICTION_PROTOCOL.md` (protokol dikunci sebelum kode dijalankan)
- `app/Services/Prediction/PredictionDailyLoggerService.php`
- `app/Services/Prediction/PredictionLogScorerService.php`
- `app/Console/Commands/LogDailyPredictionsCommand.php`
- `app/Console/Commands/ScorePredictionLogCommand.php`
- `tests/Feature/PredictionDailyLogAndScoreTest.php`
- `quant/test_prediction_api.py`
- `storage/app/prediction_log/log.jsonl` (hasil 1x jalan nyata, 267 baris)
- `output/prediction_log/scorecard.json` (hasil 1x jalan nyata scorer)

**Diubah:**
- `quant/prediction_api.py` (menambahkan field `probabilities` dan `trained_at` pada `/predict` tanpa mengubah field lama)
- `config/prediction.php` (menambahkan `official_tickers`, `log_path`, `scorecard_path`)
- `storage/app/.gitignore` (menambahkan `!prediction_log/` dan `!prediction_log/log.jsonl`)
- `routes/console.php` (menambahkan jadwal `prediction:log-daily --if-stale` tiap jam menit 15 WIB; jadwal/uji maju lama tidak disentuh)

## 2. Verifikasi Definisi Label vs Kode

Seluruh 4 aturan label pada tabel §4 diverifikasi identik dengan kode latih:
- `technical`, `technical_sentiment`: `r >= 0.015` / `r <= -0.015` / `flat` (`ExportPredictionResearchDatasetCommand.php:22,186-197`)
- `bumi_technical`: `r >= 0.027` / `r <= -0.027` / `flat` (`rebuild_prediction_research_dataset_v2.py:144-145`)
- `dewa_technical`: `r > 0.5 * atr14_pct` / `r < -0.5 * atr14_pct` / `flat` (`run_special_volatile_stock_research.py:303`; `atr14_pct` adalah rasio desimal sama dengan `r`)
- `dewa_regime`: `|r| > 0.005` -> `move`, selain itu `no_move` (`run_special_volatile_stock_research.py:302`)

## 3. Temuan Reviewer & Perbaikan

1. **BLOCKER:** `quant/test_prediction_api.py` salah merujuk `ModelStore` (seharusnya `PredictionModelStore`) dan butuh `sys.path` ke `quant/`. Diperbaiki; 3/3 tes lulus.
2. **Style (Pint):** 1 masalah gaya di `PredictionDailyLoggerService.php` (import `Collection` & konstruktor kosong). Diperbaiki; 7/7 file Pint lulus.
3. **WARNING PHP 8.5 `fgetcsv`:** parameter `$escape` eksplisit ditambahkan di `PredictionDailyLoggerService.php` dan `PredictionLogScorerService.php`.
4. **WARNING `--if-stale` loop & API outage:** `allExpectedKeysPresent()` menangani saham yang CSV-nya tertinggal agar tidak mengulang tiap jam; `--if-stale` mengecek `/health` API dulu agar gangguan sementara tidak mengunci satu hari penuh sebagai `data_unavailable`. Ditambah tes khusus error API HTTP 500.

## 4. Perintah yang Dijalankan dan Keluarannya

1. `cd laravel-app && vendor/bin/pint --test config/prediction.php routes/console.php app/Services/Prediction/PredictionDailyLoggerService.php app/Services/Prediction/PredictionLogScorerService.php app/Console/Commands/LogDailyPredictionsCommand.php app/Console/Commands/ScorePredictionLogCommand.php tests/Feature/PredictionDailyLogAndScoreTest.php`
   - Exit code: `0` — `PASS ... 7 files`
2. `cd laravel-app && php artisan test tests/Feature/PredictionDailyLogAndScoreTest.php`
   - Exit code: `0` — `Tests: 5 passed (97 assertions)`
3. `cd laravel-app && python3 -m unittest quant/test_prediction_api.py -v`
   - Exit code: `0` — `Ran 3 tests in 0.003s — OK`
4. `cd laravel-app && env -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy php artisan prediction:log-daily && php artisan prediction:score-log`
   - Exit code: `0`
   - Keluaran:
     - `Tercatat 267 baris baru (263 ok, 4 data_unavailable, 267 late; 0 sudah ada) untuk 2026-12-04.`
     - `Scorecard diperbarui: 0 dinilai, 0 menunggu 5 bar, 267 terlambat dikecualikan, 0 data_unavailable.`
     - 132 saham aktif × 2 varian dasar (`264`) + `bumi_technical` (`1`) + `dewa_technical` & `dewa_regime` (`2`) = `267` baris.
     - 4 `data_unavailable` berasal dari 2 saham yang memang gagal salinan Yahoo di `refresh.json` (`BMRT`, `ELITT`).
     - Seluruh 267 baris untuk penutupan Jumat `2026-12-04` ditandai `late: true` karena dicatat pada Senin `2026-12-07 16:45 WIB` (melewati 09:00 WIB hari bursa berikutnya), dan dikecualikan dari penilaian.
5. `cd laravel-app && env -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy php artisan prediction:log-daily` (uji idempoten nyata kedua)
   - Exit code: `0` — `Tercatat 0 baris baru (0 ok, 0 data_unavailable, 0 late; 267 sudah ada) untuk 2026-12-04.`
6. `cd laravel-app && php artisan test`
   - Exit code: `0` — `Tests: 763 passed (3695 assertions)`

## 5. Evaluasi "Selesai bila"

| Syarat | Status | Bukti |
|---|---|---|
| Protokol ditulis sebelum kode | LULUS | `docs/research/FORWARD_PREDICTION_PROTOCOL.md` |
| Tes idempoten | LULUS | `test_daily_logger_is_idempotent_and_logs_all_required_variants_and_fields` |
| Tes entri terlambat dikecualikan | LULUS | `test_late_entry_detection_and_exclusion_from_scoring` |
| Tes penilaian dengan harga buatan (termasuk batas & split `adj_close`) | LULUS | `test_scorer_hides_summary_numbers_before_60_dates_and_reveals_at_60_dates_with_exact_metrics` |
| Tes angka disembunyikan sebelum 60 tanggal | LULUS | Sama (59 tanggal: `"mengumpulkan data (59/60)"` tanpa metrik; 60 tanggal: metrik lengkap) |
| Satu kali jalan nyata menghasilkan baris untuk semua saham aktif | LULUS | `storage/app/prediction_log/log.jsonl` (267 baris untuk 132 saham aktif) & `output/prediction_log/scorecard.json` |

## 6. Yang Belum Diuji

- Eksekusi cron `schedule:run` nyata pada menit `:15` setelah `prediction:refresh-serving-prices --if-stale` menyegarkan penutupan `2026-12-07` (baru diuji lewat unit/feature test untuk logika `--if-stale` dan `late: false`).
- Perilaku saat hari libur nasional tengah minggu (protokol mengunci batas waktu 09:00 WIB hari kerja berikutnya, sehingga konservatif pada hari libur tengah minggu).

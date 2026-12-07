# Laporan PRED1 — T2 (P1a: Peringkat Lintas Saham & P1b: Backtest BUMI/DEWA)

Tanggal: 7 Des 2026

## 1. File yang Diubah

- `app/Services/Prediction/ResearchPredictionFeatureService.php`
  - Menambahkan parameter opsional `$crossSectionTickers` pada konstruktor; `forServing()` meneruskan `config('prediction.official_tickers')` (10 saham resmi).
  - Saat melayani, 10 saham resmi diurutkan di antara 10 saham resmi memakai rumus yang identik dengan `ExportPredictionResearchDatasetCommand::applyCrossSectionalReturnRanks`; saham di luar daftar resmi diurutkan di antara 10 saham resmi + dirinya sendiri.
  - Menambahkan `SINGLE_TICKER_VARIANTS` (`bumi_technical`, `dewa_technical`, `dewa_regime`) dan `featuresForVariant()` yang menetapkan `return_5d_cross_section_rank = 0.5` hanya untuk varian model satu-saham.
  - Ekspor data latih (`ExportPredictionResearchDatasetCommand`) tidak diubah.
- `app/Services/Prediction/StockPredictionCardsService.php` — menerapkan `featuresForVariant()` sebelum POST ke `/predict`.
- `app/Services/Prediction/PredictionDailyLoggerService.php` — menerapkan `featuresForVariant()` sebelum POST ke `/predict` (sehingga BUMI/DEWA menerima peringkat 10 resmi + diri sendiri untuk V6A/V6B, dan `0.5` untuk `bumi_technical`/`dewa_technical`/`dewa_regime`).
- `app/Http/Controllers/Api/ApiPredictionController.php` — menerapkan `featuresForVariant()` pada endpoint proxy `/api/predict`.
- `app/Services/Analytics/BacktestService.php`
  - Menghapus penimpaan `market_regime_bullish => null`, `regime_duration => null`, dan `return_5d_cross_section_rank => 0.5` di `technicalFeaturesForIndex()`.
  - Memeriksa `ResearchPredictionFeatureService::isIncomplete($builtFeatures)` untuk BUMI/DEWA dan melewati jendela yang fiturnya tidak lengkap.
  - Menjaga nilai non-null dari `FeatureBuilderService` tetap otoritatif (tidak tertimpa fallback DB mentah).
  - Menambahkan penjaga `isIncomplete()` dan `featuresForVariant()` di `postPrediction()`.
- `tests/Feature/ResearchPredictionFeatureServiceTest.php` — tes kesetaraan serving vs ekspor untuk 10 saham resmi (termasuk nilai seri), tes peringkat `10 resmi + diri sendiri` untuk saham luar daftar (ekstrem & tengah), dan tes payload `0.5` untuk varian BUMI/DEWA vs peringkat lintas saham untuk V6A/V6B.
- `tests/Unit/BacktestServiceTest.php` — tes payload BUMI/DEWA bebas `null` pada seluruh 15 kolom teknikal (dengan `market_regime_bullish`, `regime_duration`, dan `return_5d_cross_section_rank = 0.5`) serta melewati jendela dengan fitur tidak lengkap.

## 2. Dampak Perbaikan P1a terhadap ±130 Tebakan Serving (`2026-12-04`)

Diukur secara read-only pada `storage/app/serving_prices/stocks/*.csv` (`2026-12-04`, 130 saham aktif valid; 1 file metadata non-OHLC `rebuild_ticker_metadata.csv` dilewati) terhadap API produksi `http://127.0.0.1:8001/predict`:

- **Model `technical` (V6A):** **5 dari 130 tebakan berubah arah (3,85%)**:
  - 10 saham resmi: **0 dari 10 berubah arah** (seluruh peringkat bergeser, mis. `ASII` `0,294574 -> 0,0`, `ADRO` `0,813953 -> 1,0`, `TLKM` `0,666667 -> 0,888889`, namun tidak melintasi ambang kelas).
  - 120 saham non-resmi: **5 dari 120 berubah arah**:
    - `BACH`: `down` (`0,4121`) → `up` (`0,4114`), rank `0,922481` → `1,0`
    - `HUMI`: `up` (`0,3927`) → `down` (`0,3977`), rank `0,689922` → `0,9`
    - `MCAS`: `up` (`0,4018`) → `down` (`0,3995`), rank `0,302326` → `0,1`
    - `MDIA`: `up` (`0,4180`) → `down` (`0,4179`), rank `0,217054` → `0,0`
    - `TINS`: `down` (`0,3926`) → `up` (`0,3954`), rank `0,837209` → `1,0`
- **Varian khusus BUMI/DEWA** (rank lama semua CSV vs `0,5`): **0 dari 3 berubah**:
  - `BUMI` (`bumi_technical`): tetap `down` (`0,4581`), rank `0,643411` → `0,5`
  - `DEWA` (`dewa_technical`): tetap `down` (`0,5551`), rank `0,403101` → `0,5`
  - `DEWA` (`dewa_regime`): tetap `move` (`0,6800`), rank `0,403101` → `0,5`

## 3. Temuan Reviewer & Tester yang Diperbaiki

1. **BLOCKER:** `tests/Unit/BacktestServiceTest.php:284` memeriksa `$incompleteResult['results']`, padahal `BacktestService::runForStock()` mengembalikan `['error' => 'Tidak ada hasil backtest']` saat seluruh jendela dilewati. Diperbaiki untuk menegaskan kunci `error` ada dan `results` tidak ada.
2. **WARNING:** `BacktestService.php` sebelumnya masih menimpa fitur CSV `$builtFeatures` dengan fallback DB mentah dan berisiko menutupi fitur CSV yang tidak lengkap. Diperbaiki: cek `isIncomplete($builtFeatures)` terlebih dahulu untuk BUMI/DEWA dan jaga nilai non-null `$builtFeatures` tetap dominan.
3. **WARNING:** `ApiPredictionController.php` ditambahkan `featuresForVariant()` agar seluruh jalur PHP ke `/predict` konsisten.
4. **Style (Pint):** 3 file diperbaiki dan lulus `vendor/bin/pint --test`.

## 4. Perintah yang Dijalankan dan Keluarannya

1. `cd laravel-app && vendor/bin/pint --test app/Services/Prediction/ResearchPredictionFeatureService.php app/Services/Prediction/StockPredictionCardsService.php app/Services/Prediction/PredictionDailyLoggerService.php app/Services/Analytics/BacktestService.php app/Http/Controllers/Api/ApiPredictionController.php tests/Feature/ResearchPredictionFeatureServiceTest.php tests/Unit/BacktestServiceTest.php`
   - Exit code: `0` — `PASS ... 7 files`
2. `cd laravel-app && php artisan test tests/Feature/ResearchPredictionFeatureServiceTest.php tests/Unit/BacktestServiceTest.php tests/Feature/PredictionDailyLogAndScoreTest.php`
   - Exit code: `0` — `Tests: 11 passed (313 assertions)`
3. Pengukuran dampak P1a read-only (`2026-12-04`, 130 saham via `/predict`): 5/130 `technical` berubah arah, 0/3 varian khusus BUMI/DEWA berubah.
4. `cd laravel-app && php artisan test`
   - Exit code: `0` — `Tests: 766 passed (3899 assertions)`

## 5. Evaluasi "Selesai bila"

| Syarat | Status | Bukti |
|---|---|---|
| Nilai serving = nilai ekspor untuk 10 saham resmi pada tanggal sama | LULUS | `test_serving_cross_section_rank_matches_export_for_official_tickers_and_uses_official_plus_self_for_others` |
| Saham luar daftar memakai 10 resmi + dirinya; BUMI/DEWA menerima 0,5 | LULUS | Sama + `test_bumi_and_dewa_special_variants_receive_0_5_while_v6a_v6b_receive_official_plus_self` |
| Ekspor data latih tidak berubah | LULUS | `git diff app/Console/Commands/ExportPredictionResearchDatasetCommand.php` kosong |
| Laporan menyebut berapa dari ±130 tebakan berubah | LULUS | 5 dari 130 (`BACH`, `HUMI`, `MCAS`, `MDIA`, `TINS`); 0/3 untuk varian BUMI/DEWA |
| Tes memeriksa payload backtest BUMI/DEWA bebas `null` & jendela tak lengkap dilewati | LULUS | `test_backtest_bumi_and_dewa_payload_has_no_null_features_and_skips_incomplete_windows` |

## 6. Yang Belum Diuji

- Dampak P1a pada varian `technical_sentiment` (V6B) lintas 130 saham belum diukur secara terpisah karena memerlukan artikel berita per saham dari DB (hanya `technical` V6A dan 3 varian khusus BUMI/DEWA yang diukur).

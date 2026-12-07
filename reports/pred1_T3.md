# Laporan PRED1 — T3 (P1c: Klaim Basi & P1d: Label BUY/SELL dan Persentase Keyakinan)

Tanggal: 7 Des 2026

## 1. File yang Diubah / Dibuat

**Baru:**
- `app/Support/PredictionDisplay.php` — satu helper terpusat untuk memetakan status internal DSS/model (`Bullish Support` / `Warning` / `Wait and See` / `Data Tidak Cukup`) ke label netral (`Model: naik` / `Model: turun` / `Model: datar` / `Model: tanpa data`) serta merangkum status evaluasi ulang terakhir dari `retrain_history.jsonl` (termasuk peringatan penolakan dan perbedaan label `"akurasi rezim"` untuk `dewa_regime` vs `"akurasi arah"` untuk varian arah).
- `tests/Feature/PredictionDisplayAndClaimsTest.php` — tes unit helper dan tes halaman untuk `/analytics`, `dashboard.partials.sidebar`, `/watchlist`, `/evaluasi`, dan `/evaluasi/{code}`.

**Diubah:**
- `app/Services/Prediction/StockPredictionCardsService.php` — mendukung `config('prediction.retrain_history_path')` dengan fallback ke `storage/app/prediction/retrain_history.jsonl`.
- `resources/views/analytics/index.blade.php`
  - Menghapus angka basi yang ditulis keras (`macro F1 0.41`, `directional accuracy 0.51`, `sudah dipromosikan ... menang vs model lama`, serta klaim Juli 2026 V6A/V6B `44.0%`, `42.6%`, `40.6%`, `37.1%`, `diukur 2026-07-20`).
  - Menampilkan status evaluasi ulang terakhir dari `retrain_history.jsonl` tepat di bawah header tiap kartu prediksi; kartu yang kandidat barunya ditolak (`candidate_only`, termasuk BUMI & DEWA) menampilkan peringatan `"Tidak lolos evaluasi ulang, jangan dipakai."` dengan ikon `<x-heroicon-o-exclamation-triangle>`.
  - Menyembunyikan persentase keyakinan/probabilitas (`Probability` / `Regime Probability` `%`, `($prediction['confidence'])`, dan `• {{ $decision['confidence'] }}`).
  - Mengganti tampilan status internal dengan `PredictionDisplay::statusLabel(...)` berwarna netral.
- `resources/views/dashboard/partials/sidebar.blade.php` — mengganti badge `BUY` hijau / `SELL` merah / `HOLD` amber dengan badge netral `.watchlist-status-model` bertuliskan `Model: naik / turun / datar / tanpa data` lewat `PredictionDisplay::statusLabel(...)` **hanya bila keputusan model benar-benar dihitung**; saat `watchlist_insights` kosong (Dashboard tidak memanggil model), badge model tidak ditampilkan sama sekali.
- `app/Services/Analytics/DecisionSupportService.php` — mengubah narasi di `narrativeSummary()` (`baris 1325`) dari `'keputusan: '.$status.' (confidence '.$confidence.')'` menjadi `'keputusan: '.PredictionDisplay::statusLabel($status)` sehingga halaman Analytics tidak lagi menampilkan `"Bullish Support"` maupun `"(confidence ...)"` (status dan confidence internal di array kembalian tetap utuh).
- `resources/css/app.css` — menambahkan `.watchlist-status-model` (warna slate netral, border eksplisit, `text-transform: none`, `white-space: nowrap`) setelah override `.watchlist-status` di akhir stylesheet; `npm run build` dijalankan.
- `resources/views/watchlist/index.blade.php` — menggunakan `PredictionDisplay::statusLabel(...)` dengan badge netral dan menghapus `Conf: {{ $decision['confidence'] }}`.
- `resources/views/evaluasi/index.blade.php` — menghapus `Avg Confidence`, kolom `Confidence` beserta progress bar `%`, dan `({{ round($r['confidence']*100,1) }}%)`; mengganti tampilan status dengan `PredictionDisplay::statusLabel(...)`.
- `resources/views/evaluasi/show.blade.php` — menghapus `Confidence: {{ $conf }}%` dan mengganti status dengan `PredictionDisplay::statusLabel(...)`.

Nama status internal pada `DecisionSupportService` tidak diubah; log P0 tetap mencatat `probabilities`.

## 2. Temuan Reviewer, Tester & Audit yang Diperbaiki

1. **CSS cascade override (`resources/css/app.css`):** `.watchlist-status-model` awalnya diletakkan sebelum `.watchlist-status` akhir file sehingga border dan letter-spacing tertimpa. Dipindahkan setelah `.watchlist-status-sell` dan `npm run build` dijalankan ulang.
2. **Peringatan retrain saat `data_unavailable`:** Banner status/peringatan `retrain_history.jsonl` dipindahkan tepat di bawah header kartu agar tetap tampil walau fitur sedang `data_unavailable` atau `sentimentUnavailable`.
3. **Label `dewa_regime`:** `PredictionDisplay::retrainCardStatus()` kini menampilkan `"akurasi rezim"` untuk `dewa_regime` dan `"akurasi arah"` untuk varian arah.
4. **Tes halaman:** Diperkuat dengan salinan CSV serving agar `Http::fake` benar-benar mengeksekusi kartu prediksi penuh (`11` request pada `/analytics` dan real prediction di `/evaluasi/BBCA`), plus memperbaiki parameter view tes (`stocks`, `computedAt`, `scenario_flat`, `WatchlistService::add`).
5. **Temuan Audit #1 (Dashboard tanpa insight model):** `resources/views/dashboard/partials/sidebar.blade.php` tidak lagi mengisi status bawaan `Hold` saat `$watchlistInsights` kosong (`StockDashboardService.php:66`), dan menyembunyikan badge `.watchlist-status-model` bila tidak ada keputusan model yang dihitung. Ditambahkan tes `GET /dashboard` dan render partial tanpa insight yang memastikan teks `"Model:"` tidak muncul.
6. **Temuan Audit #2 (Narasi DSS di Analytics):** `DecisionSupportService.php:1325` diperbaiki memakai `PredictionDisplay::statusLabel($status)` tanpa bagian `(confidence ...)`. Ditambahkan assertion pada tes `/analytics?code=BBCA` dengan DSS sungguhan bahwa `"Bullish Support"` dan `"confidence"` tidak muncul, sementara `"keputusan: Model: naik"` tampil.

## 3. Perintah yang Dijalankan dan Keluarannya

1. `cd laravel-app && vendor/bin/pint --test app/Support/PredictionDisplay.php app/Services/Prediction/StockPredictionCardsService.php app/Services/Analytics/DecisionSupportService.php tests/Feature/PredictionDisplayAndClaimsTest.php`
   - Exit code: `0` — `PASS`
2. `cd laravel-app && php artisan test tests/Feature/PredictionDisplayAndClaimsTest.php tests/Unit/DecisionSupportServiceTest.php`
   - Exit code: `0` — `Tests: 9 passed (86 assertions)`
3. `cd laravel-app && npm run build`
   - Exit code: `0` — `public/build/assets/app-CKKaPFDQ.css` & `app-C_vmseUr.js` `✓ built in 2.20s`
4. `cd laravel-app && php artisan test`
   - Exit code: `0` — `Tests: 770 passed (3971 assertions)`

## 4. Evaluasi "Selesai bila"

| Syarat | Status | Bukti |
|---|---|---|
| Klaim basi DEWA/V6A/V6B dihapus & diganti status dari `retrain_history.jsonl` | LULUS | `test_analytics_removes_stale_hardcoded_claims_shows_retrain_history_and_hides_confidence_percentages` |
| Kartu BUMI/DEWA yang kandidatnya ditolak menampilkan peringatan "Tidak lolos evaluasi ulang, jangan dipakai." | LULUS | Sama (diuji untuk `BUMI` dan `DEWA`) |
| Sidebar Dashboard mengganti BUY/SELL dengan "Model: naik / turun / datar" warna netral lewat satu helper; status internal tetap | LULUS | `test_dashboard_sidebar_and_watchlist_use_neutral_model_labels_without_buy_sell_or_confidence` + `DecisionSupportServiceTest` (5/5 lulus) |
| Persentase keyakinan model disembunyikan dari Evaluasi, Analytics, Watchlist, Dashboard | LULUS | `PredictionDisplayAndClaimsTest` (semua 4 halaman diuji) |
| Tanpa emoji baru, pakai `<x-heroicon-o-*>`, `npm run build` hijau | LULUS | `<x-heroicon-o-exclamation-triangle>` + Vite build `✓ built in 3.34s` |

## 5. Yang Belum Diuji

- Tampilan visual langsung di browser (desktop dan HP) diserahkan ke tahap audit akhir (§11 butir 5).
- Halaman `backtest/index.blade.php` tidak diubah karena P1d menetapkan cakupan `(Evaluasi, Analytics, Watchlist, Dashboard)`.

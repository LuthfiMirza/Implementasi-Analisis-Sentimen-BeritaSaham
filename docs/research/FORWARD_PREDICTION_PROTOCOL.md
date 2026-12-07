# Protokol Uji Maju Pencatatan Prediksi Harian (PRED1 / P0)

> Dikunci: 7 Desember 2026 (sebelum kode pencatat/penilai dijalankan).
> Sumber aturan: `docs/research/PRED1_PLAN_perbaikan_prediksi.md` §4.
> Sifat: **pengumpul bukti jujur (paper / observasi)** — bukan sinyal beli/jual, tidak menyentuh order broker,
> Telegram, atau tabel database `sentimena_dashboard`.

## 1. Tujuan

Mengukur performa nyata model prediksi produksi (`V6A`, `V6B`, `BUMI`, `DEWA`) pada seluruh saham aktif secara
prospektif (maju) mulai Desember 2026, termasuk ±120 saham di luar 10 saham resmi yang belum punya angka uji mundur.

## 2. Cakupan Saham dan Varian

- **Saham:** seluruh saham dengan `stocks.is_active = true`.
- **Daftar 10 saham resmi (`official10 = true`):** `BBCA`, `BBRI`, `BMRI`, `TLKM`, `ASII`, `GOTO`, `INDF`, `ICBP`, `ADRO`, `UNVR`.
- **Varian yang dicatat:**
  - Semua saham aktif: `technical` (model V6A yang dipakai DSS) dan `technical_sentiment` (model V6B).
  - Tambahan khusus `BUMI`: `bumi_technical`.
  - Tambahan khusus `DEWA`: `dewa_technical` dan `dewa_regime`.

## 3. Jalur Pencatatan (`php artisan prediction:log-daily`)

- **Berkas log:** `storage/app/prediction_log/log.jsonl` (append-only, ikut git melalui pengecualian di `storage/app/.gitignore`).
- **Fitur:** dibangun melalui jalur produksi yang sama dengan halaman (`FeatureBuilderService` + `ResearchPredictionFeatureService::forServing()`), bukan salinan rumus terpisah.
- **API prediksi:** memanggil endpoint `/predict` pada `quant/prediction_api.py` yang mengembalikan probabilitas semua kelas (`probabilities`) serta `model_version` dan `trained_at`. Fallback heuristik PHP **tidak pernah** dicatat sebagai `status: "ok"`.
- **Skema tiap baris JSONL:**
  - `feature_date` (string `YYYY-MM-DD`): tanggal bar fitur terakhir yang dipakai model.
  - `logged_at` (string ISO-8601 zona `Asia/Jakarta`): waktu pencatatan.
  - `ticker` (string): kode saham.
  - `variant` (string): salah satu dari 5 varian di §2.
  - `model_version` (string|null): versi model dari metadata.
  - `trained_at` (string|null): timestamp pelatihan model dari metadata.
  - `direction` (`up` | `flat` | `down` | `null`, untuk varian arah) **atau** `regime` (`move` | `no_move` | `null`, untuk `dewa_regime`).
  - `probabilities` (object kelas → probabilitas | `null`): seluruh kelas model.
  - `atr14_pct` (float|null): nilai `atr14_pct` (rasio desimal `ATR14 / close`) pada `feature_date`.
  - `official10` (bool): apakah saham termasuk 10 saham resmi.
  - `status` (`ok` | `data_unavailable`): `ok` hanya bila fitur lengkap dan API prediksi mengembalikan prediksi model; selain itu `data_unavailable`.
  - `late` (bool): penanda keterlambatan sesuai §4.
- **Idempoten:** kunci unik `(feature_date, ticker, variant)`. Baris yang sudah ada di `log.jsonl` tidak pernah diubah atau dihapus; pemanggilan ulang hanya menambahkan kunci yang belum ada.
- **Tidak ada isi mundur (no backfill):** tanggal masa lalu tidak boleh diisi mundur.

## 4. Syarat Sah dan Jadwal

- **Penutupan terakhir pasar:** tanggal bar terakhir pada salinan harga serving `storage/app/serving_prices/IHSG.csv`.
- **Batas waktu sah:** sebuah entri sah (`late: false`) **hanya bila**:
  1. `feature_date` sama persis dengan penutupan terakhir pasar (`IHSG.csv`), **dan**
  2. `logged_at` tercatat **sebelum 09:00:00 WIB pada hari bursa berikutnya** (hari kerja Senin–Jumat pertama setelah `feature_date`).
- Entri di luar syarat tersebut tetap dicatat (bila dipanggil) dengan `late: true` dan **dikecualikan** dari penilaian.
- **Jadwal (`routes/console.php`):** `prediction:log-daily --if-stale` dicek tiap jam (menit 15, zona `Asia/Jakarta`). Mode `--if-stale` hanya berjalan bila salinan harga hari itu sudah segar (`storage/app/serving_prices/refresh.json` memuat `close_date` ≥ tanggal penutupan yang diharapkan) dan penutupan terakhir belum lengkap tercatat.

## 5. Penilaian (`php artisan prediction:score-log`)

- **Keluaran:** `output/prediction_log/scorecard.json`.
- **Entri yang dinilai:** hanya baris dengan `status == "ok"` dan `late == false` yang sudah memiliki minimal **5 bar perdagangan sesudah `feature_date`** pada berkas harga serving `storage/app/serving_prices/stocks/{TICKER}.csv`.
- **Konsistensi harga (dividen/split):** harga masuk (`t`) dan harga keluar (`t+5`) dibaca dari berkas CSV salinan harga yang sama memakai `adj_close` (jatuh ke `close` bila `adj_close` tidak tersedia):
  `r = (close_adj[t+5] / close_adj[t]) - 1`.
- **Definisi label nyata** (terverifikasi identik dengan kode latih; `atr14_pct` dan `r` keduanya berbentuk rasio desimal):

  | Varian | Label nyata | Sumber di kode |
  |---|---|---|
  | `technical`, `technical_sentiment` | `up` bila `r >= +0.015`, `down` bila `r <= -0.015`, sisanya `flat` | `ExportPredictionResearchDatasetCommand` (`--threshold-v2`) |
  | `bumi_technical` | `up` bila `r >= +0.027`, `down` bila `r <= -0.027`, sisanya `flat` | `rebuild_prediction_research_dataset_v2.label_direction` |
  | `dewa_technical` | `up` bila `r > 0.5 * atr14_pct`, `down` bila `r < -0.5 * atr14_pct`, sisanya `flat` | `run_special_volatile_stock_research.py` |
  | `dewa_regime` | `move` bila `|r| > 0.005`, sisanya `no_move` | `run_special_volatile_stock_research.py` |

- **Kelompok penilaian:**
  - `official10` (`technical`, `technical_sentiment`)
  - `other` (`technical`, `technical_sentiment`)
  - `BUMI` (`bumi_technical`)
  - `DEWA` (`dewa_technical`, `dewa_regime`)
- **Metrik per kelompok & varian (hanya ditampilkan setelah `date_count >= 60`):**
  - `entry_count`: jumlah entri sah yang dinilai.
  - `date_count`: jumlah tanggal `feature_date` unik yang dinilai.
  - `accuracy`: proporsi prediksi tepat.
  - `actual_class_shares`: porsi tiap kelas nyata.
  - `majority_class` & `majority_baseline_accuracy`: akurasi strategi "selalu tebak kelas terbanyak".
  - `mean_daily_accuracy_diff`: rata-rata per tanggal dari `(akurasi model tanggal d − porsi kelas terbanyak global pada tanggal d)`.
  - `up_excess_return_5d_net` (varian arah saja; `null` untuk `dewa_regime`): rata-rata `(r_i − rata-rata r semua saham tersedia pada tanggal d − 0.008)` atas seluruh entri yang ditebak `up`.
- **Gerbang 60 tanggal:** sebelum `date_count >= 60`, scorecard **tidak boleh menampilkan angka ringkasan performa** (akurasi, porsi kelas, return); hanya menampilkan `ready: false`, `status: "mengumpulkan data (n/60)"`, `entry_count`, dan `date_count`.
- **Evaluasi resmi pertama:** setelah 60 tanggal bursa terkumpul (perkiraan Maret 2027).

## 6. Amandemen

- 7 Des 2026: Protokol dikunci sebelum pencatatan pertama. Bila ditemukan cacat pada kode pencatat di kemudian hari, entri terdampak dinyatakan batal lewat amandemen bertanggal di bagian ini dan tidak dihapus dari `log.jsonl`.

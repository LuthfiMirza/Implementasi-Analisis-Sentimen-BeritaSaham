# Laporan PRED1 — T5 (P1e: Akurasi Saham Non-Resmi & P1f: Evaluasi Ulang DEWA Gradient Boosting)

Tanggal: 7 Des 2026

## 1. File yang Diubah / Dibuat

**Baru:**
- `quant/research_pred1/eval_non_official_v6a.py` — uji mundur walk-forward P1e: melatih V6A (`RandomForestClassifier`, setelan produksi, 15 fitur teknikal V6A, label ±1,5% 5 bar) **hanya** pada 10 saham resmi, menilai saham non-resmi pada jendela uji yang sama (`build_folds`, `purge_days=5`, `min_train_days=252`, `test_window_days=126`, 8 fold terakhir), memakai peringkat lintas saham P1a (`10 resmi + diri sendiri`) dan pengecualian label lonjakan harian `> 35%` dari dataset beku T4.
- `quant/research_pred1/test_eval_non_official_v6a.py` — tes unit peringkat `10 resmi + diri sendiri`, gerbang P1e, latih khusus 10 resmi, `purge_days=5`, dan pengecualian lonjakan `> 35%`.
- `quant/test_train_volatile_stock_models.py` — tes unit evaluasi walk-forward `dewa_technical` Gradient Boosting (termasuk ketiadaan kelas di fold awal dan skema `research_metrics_reference`).
- `output/research_pred1/p1e_non_official_v6a.json` — hasil lengkap 8 fold P1e.

**Diubah:**
- `quant/train_volatile_stock_models.py` — menambahkan `evaluate_walk_forward()` (`build_folds`, `purge_days=5`, 8 fold, `RandomBaselineModel` berdasar prior fold latih) untuk algoritma produksi `gradient_boosting` DEWA sehingga `metadata["research_metrics_reference"]["models"]` terisi skor segar `gradient_boosting`, `random_baseline`, dan `majority_class`.
- **Tidak diubah (§2 & §5 P1f):** `app/Console/Commands/RetrainVolatilePredictionModelsCommand.php` (gerbang tidak diubah), `storage/app/prediction/*.joblib` dan `*_metadata.json` (tidak ada latih ulang/promosi).

## 2. Hasil P1e — Akurasi Saham di Luar 10 Resmi (Data Beku T4 `2026-12-07`)

Dataset beku: `dataset_sha256 = 098ceafbf75d2e7b6849b9b5f3ced74be0b1a5b18043c6127503c2f32b80a2ae` (`51.834` baris bersih 10 resmi; `2.629.670` baris bersih lintas `906` emiten non-resmi; `4.603` baris label non-resmi dan `0` baris 10 resmi dikeluarkan karena lonjakan harian `> 35%`).

### Ringkasan Gerbang Terkunci (§5 P1e: rata-rata `akurasi − porsi kelas terbanyak ≥ +3,0 pp` DAN positif di `≥ 6/8` fold)

| Kelompok Uji (8 fold, purge 5 hari) | Baris Uji | Akurasi Rata-rata | Porsi Kelas Terbanyak | Selisih Rata-rata | Fold Positif | Macro-F1 | Vonis Gerbang |
|---|---:|---:|---:|---:|---:|---:|---|
| **`active_non_official` (122 saham aktif non-resmi)** | 103.075 | 42,89% | 38,27% | **+4,62 pp** | **6 / 8** | 0,4124 | **LULUS** |
| `active_non_official_ex_bumi_dewa` (120 saham) | 101.059 | 42,85% | 38,28% | **+4,57 pp** | **6 / 8** | 0,4122 | **LULUS** |
| `all_t4_non_official` (906 saham non-resmi T4) | 804.871 | 44,72% | 39,33% | **+5,39 pp** | **7 / 8** | 0,4332 | **LULUS** |
| `official_10_oos` (pembanding 10 resmi) | 10.011 | 40,07% | 39,32% | +0,75 pp | 5 / 8 | 0,3686 | (referensi) |

### Rincian 8 Fold `active_non_official`

| Fold | Latih s/d | Uji | Saham | Baris | Akurasi | Kelas Terbanyak | Selisih | Macro-F1 |
|---:|---|---|---:|---:|---:|---:|---:|---:|
| 1 | 2022-03-04 | 2022-03-14..2022-09-20 | 85 | 10.316 | 43,74% | 33,56% | +10,18 pp | 0,4418 |
| 2 | 2022-09-13 | 2022-09-21..2023-03-16 | 89 | 10.890 | 44,40% | 39,30% | +5,10 pp | 0,4420 |
| 3 | 2023-03-09 | 2023-03-17..2023-10-04 | 102 | 12.017 | 44,09% | 34,10% | +9,99 pp | 0,4360 |
| 4 | 2023-09-26 | 2023-10-05..2024-04-18 | 109 | 13.321 | 45,92% | 36,21% | +9,71 pp | 0,4508 |
| 5 | 2024-04-03 | 2024-04-19..2024-10-23 | 110 | 13.758 | 39,48% | 36,09% | +3,39 pp | 0,3853 |
| 6 | 2024-10-16 | 2024-10-24..2025-05-14 | 113 | 13.890 | 42,81% | 39,55% | +3,25 pp | 0,3995 |
| 7 | 2025-05-05 | 2025-05-15..2025-11-17 | 115 | 14.291 | 40,37% | 41,00% | **−0,63 pp** | 0,3800 |
| 8 | 2025-11-10 | 2025-11-18..2026-06-08 | 116 | 14.592 | 42,33% | 46,36% | **−4,03 pp** | 0,3636 |

**Keputusan UI sesuai aturan terkunci §5 P1e:** karena ketiga himpunan non-resmi **LULUS** gerbang terkunci (`+4,62 pp`, `6/8`), mode gagal ("tampilkan 'belum terbukti untuk saham ini' tanpa arah") **tidak dipicu**.

**Catatan kejujuran & keterbatasan wajib (§0 & §6):**
1. **Penurunan performa di 2 fold terbaru:** `active_non_official` lulus tepat di batas `6/8`, dan **2 fold yang gagal adalah 2 fold paling baru** (Mei 2025–Jun 2026: `−0,63 pp` dan `−4,03 pp`).
2. **Efek pemisahan volatilitas/`flat` (Fase S3):** akurasi non-resmi lebih tinggi dari 10 resmi kemungkinan besar didorong pemisahan saham bergejolak rendah (`flat`) vs tinggi (`up`/`down`) melalui `atr14_pct`, **bukan** bukti kemampuan menebak arah yang menguntungkan setelah biaya. Bukti prospektif sesungguhnya dikumpulkan P0 (`prediction:log-daily`).
3. **Bias bertahan hidup & aksi korporasi Yahoo (§6):** hanya mencakup emiten yang masih tercatat pada 2026; `4.603` baris label lonjakan `> 35%` dikeluarkan (tidak diperbaiki tangan).

## 3. Hasil P1f — Evaluasi Ulang Walk-Forward DEWA Gradient Boosting (Read-Only)

Diukur pada `output/prediction_research/dataset_dewa_special.csv` (`label_dewa_atr0_5_h5d`, 8 fold terakhir) tanpa menimpa artefak produksi:

| Setelan | Model | Macro-F1 | Akurasi Arah |
|---|---|---:|---:|
| **`purge_days = 5` (produksi)** | `gradient_boosting` | **0,3673** | **43,55%** |
| `purge_days = 5` | `random_baseline` | 0,2640 | 39,58% |
| `purge_days = 5` | `majority_class` | 0,1913 | 41,27% |
| `purge_days = 0` (pembanding klaim lama) | `gradient_boosting` | 0,3704 | 43,35% |
| `purge_days = 0` | `random_baseline` | 0,2750 | 40,18% |

Skor walk-forward baru (`macro-F1 0,3673`, `akurasi 43,55%`) jauh di bawah klaim keras lama Juli 2026 (`0,4102` / `50,50%`), dan kini gerbang `prediction:retrain-volatile` dapat menilai `dewa_technical` pada jadwal mingguan berikutnya tanpa error `"no fresh walk-forward score for the production algorithm"`.

## 4. Temuan Reviewer yang Diperbaiki

1. `train_volatile_stock_models.py`: menambahkan `.reindex(class_labels, fill_value=0.0)` pada `train_probs` agar `RandomBaselineModel` tidak `KeyError` bila fold latih awal belum memuat semua kelas (ditambah unit test khusus).
2. `train_volatile_stock_models.py`: menghapus polusi kunci non-metrik (`fold_id`, `train_rows`, `test_rows`) dari `mean_metrics` dan memakai jumlah fold terevaluasi untuk `fold_count`.
3. `eval_non_official_v6a.py` & `test_eval_non_official_v6a.py`: hapus baris duplikat mati di `adjust_ohlcv_df`, pakai `~np.isfinite(future_ret_5d)`, ganti `assert` menjadi `RuntimeError`, dan perbaiki tes batas tepat `6` positif + `2` negatif.

## 5. Perintah yang Dijalankan dan Keluarannya

1. `cd laravel-app && python3 -m unittest quant/research_pred1/test_eval_non_official_v6a.py quant/test_train_volatile_stock_models.py -v`
   - Exit code: `0` — `Ran 5 tests ... OK`
2. `cd laravel-app && python3 quant/research_pred1/eval_non_official_v6a.py`
   - Exit code: `0` — `output/research_pred1/p1e_non_official_v6a.json`
3. `cd laravel-app && php artisan test tests/Feature/RetrainVolatilePredictionModelsCommandTest.php`
   - Exit code: `0` — `Tests: 8 passed (40 assertions)`
4. `cd laravel-app && git diff app/Console/Commands/RetrainVolatilePredictionModelsCommand.php storage/app/prediction/`
   - Exit code: `0` — kosong (tidak tersentuh).

## 6. Evaluasi "Selesai bila"

| Syarat | Status | Bukti |
|---|---|---|
| P1e: V6A dilatih hanya pada 10 resmi, dinilai pada saham lain (`build_folds`, purge 5, 252/126, 8 fold) pada data T4 | LULUS | `output/research_pred1/p1e_non_official_v6a.json`, 3 unit test lulus |
| P1e: terapkan hasil gerbang apa adanya (gagal -> sembunyikan arah; lulus -> pertahankan) | LULUS | Lulus gerbang (`+4,62 pp`, `6/8`); keterbatasan & degradasi fold 7–8 dilaporkan jujur |
| P1f: evaluasi walk-forward Gradient Boosting DEWA ditambahkan ke `train_volatile_stock_models.py`, gerbang tidak diubah, artefak produksi tidak ditimpa | LULUS | 2 unit test lulus, `RetrainVolatilePredictionModelsCommandTest` 8/8 lulus, diff gerbang & `storage/app/prediction/` kosong |

## 7. Yang Belum Diuji

- Eksekusi nyata `php artisan prediction:retrain-volatile` sengaja tidak dijalankan sesuai larangan §2 butir 2.

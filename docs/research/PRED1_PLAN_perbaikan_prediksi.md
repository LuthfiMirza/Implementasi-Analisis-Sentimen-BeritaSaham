# PRED1 — Memperbaiki prediksi: benarkan dulu, ukur, lalu uji yang masih mungkin

> Status: PLAN, belum dikerjakan (7 Des 2026). Ditulis Claude (juga auditor). Dikerjakan worker user lewat
> Codex, satu tugas per chat, mengikuti `../../../WORKFLOW-CODEX.md`.
> Aturan uji di §6–§8 **terkunci** sejak file ini di-commit; perubahan hanya lewat amandemen bertanggal di §12,
> ditulis SEBELUM hasil yang terkait dilihat.

## 0. Baca ini dulu: apa yang bisa dan tidak bisa diperbaiki

Akurasi arah (naik/datar/turun, 5 hari) sekitar **40%**; tebakan acak sekitar 33%. Plan ini **tidak punya target
"akurasi X%"**, karena cara-cara biasa untuk menaikkannya sudah diuji dan gagal. Worker **dilarang mengulang**:

| Sudah dicoba | Hasil | Sumber |
|---|---|---|
| Horizon 1/3/7/30 hari | terbaik 40,5%, tidak berarti | Fase S2 (`docs/audit_history/plan_era1_skripsi_ml.md`) |
| Ganti algoritma (RF vs Gradient Boosting) | tidak lebih baik | Fase S2 |
| Hanya ambil tebakan berkeyakinan tinggi | makin yakin makin rugi; setelah biaya semua negatif | Fase S4 |
| Tambah MACD, Bollinger, Stochastic, ADX, VWAP, OBV | macro-F1 −0,001; akurasi +1 poin | `output/prediction_research/dss_indicator_ml_feature_experiment.txt` |
| Tekanan beli/jual dari volume | kalah dari tebakan acak | `buying_pressure_walkforward_validation.txt` |
| Sentimen berita sebagai fitur | tidak menambah (cakupan saat itu rendah) | Fase A/C, V6B |
| Net buy asing | gagal | `docs/research/FOREIGN_NET_BUY_PROTOCOL.md` |
| Pola candle/bentuk chart | tidak unggul dari beli acak | `plan.md` PA1–PA6 |
| 12 strategi harian | 0 lolos | `reports/research_tm1_time_machine_20261203.md` |

Diagnosis yang sudah ada (Fase S3): model lebih banyak belajar **seberapa liar** harga akan bergerak daripada
**ke arah mana**.

Yang masih bisa dikerjakan:

| Bagian | Isi | Peluang berhasil (penilaian Claude) |
|---|---|---|
| P0 | Catat semua tebakan setiap hari, nilai 5 hari kemudian | pasti jadi; hasilnya apa adanya |
| P1 | Benarkan hitungan dan tampilan yang salah/menyesatkan | pasti jadi |
| P2 | Peringatan gejolak (bukan arah) untuk ukuran posisi | kemungkinan besar (sudah ada bukti di 10 saham) |
| P3 | Satu uji arah baru: peringkat relatif di ratusan saham | belum tentu; gagal lebih mungkin daripada lulus |

## 1. Wajib dibaca worker sebelum mengedit

`CLAUDE.md` (termasuk "Status proyek": uang asli), `plan.md` Fase DSS1 sampai akhir, file ini seluruhnya.
Untuk P1: `app/Services/Prediction/*`, `app/Services/Analytics/{DecisionSupportService,BacktestService}.php`.
Untuk P2/P3: `quant/train_prediction_models.py` (`build_folds`, `evaluate_predictions`),
`quant/rebuild_yfinance_ohlcv.py`, `quant/research_tm1/data.py`.

## 2. Larangan (semua tugas)

1. Tidak ada label BELI/JUAL, rekomendasi, atau angka peluang di produk.
2. Jangan menjalankan perintah latih ulang/promosi, jangan menimpa `storage/app/prediction/*.joblib` atau
   metadatanya, jangan melonggarkan gerbang retrain.
3. Jangan ubah `data/stocks/*.csv` atau `data/IHSG.csv` dengan tangan. Jangan menulis ke tabel database
   `sentimena_dashboard` (riset hanya membaca).
4. Jangan ubah aturan uji maju yang sedang berjalan (Pola A/B, B-S8, FWD-R6/R6A, tanda manual) atau lognya.
5. Tidak ada order broker, tidak ada kirim Telegram.
6. Jangan `git add -A`, **jangan commit atau push** (Claude yang commit setelah audit). Pohon kerja sudah punya
   perubahan milik job otomatis: catat `git status` sebelum mulai dan jangan sentuh file itu.
7. Hasil gagal dilaporkan apa adanya. Dilarang mencoba setelan lain sampai lulus.
8. UI: `<x-heroicon-o-*>`, tanpa emoji; setelah ubah Blade/CSS jalankan `npm run build`.
9. Sebelum serah terima: `php artisan test` penuh hijau, `vendor/bin/pint --test <file PHP yang diubah>`, dan
   untuk kode Python tes unit di `quant/`.

**Bentrok dengan UI1:** UI1 masih berjalan (berikutnya F2b, lalu F3/F5 yang menyentuh `analytics/index`). Tugas
PRED1 yang mengubah Blade (T3, T6) tidak boleh dikerjakan bersamaan dengan tugas UI1.

## 3. Urutan tugas

| # | Tugas | Ukuran | Bergantung |
|---|---|---|---|
| T1 | P0: pencatat dan penilai tebakan harian | sedang | — **(kerjakan pertama: waktu tidak bisa diulang)** |
| T2 | P1a + P1b: peringkat lintas saham dan backtest | kecil | — |
| T3 | P1c + P1d: teks basi, label BUY/SELL, angka keyakinan | kecil | — |
| T4 | Data beku untuk riset (dipakai T5, T6, T7) | sedang | — |
| T5 | P1e + P1f: akurasi saham lain, evaluasi ulang model DEWA | sedang | T4 (data) untuk P1e |
| T6 | P2: uji peringatan gejolak, lalu tampilkan bila lulus | sedang | T4 |
| T7 | P3a: mesin peringkat + tes kebocoran (belum menjalankan uji akhir) | besar | T4 |
| T8 | P3b: satu kali uji akhir + laporan | kecil | audit T7 |

## 4. P0 — Catat tebakan, nilai belakangan (T1)

**Kenapa:** akurasi 40% berasal dari uji mundur pada 10 saham. Untuk 120 saham lain dan untuk kondisi pasar
sekarang tidak ada angka sama sekali.

**Sebelum kode:** tulis `docs/research/FORWARD_PREDICTION_PROTOCOL.md` berisi aturan di bawah.

**Pencatat** `php artisan prediction:log-daily`:
- Semua saham aktif. Varian: `technical` (dipakai DSS) dan `technical_sentiment`; ditambah `bumi_technical`
  untuk BUMI, `dewa_technical` dan `dewa_regime` untuk DEWA.
- Append-only ke `storage/app/prediction_log/log.jsonl` (ikut git; tambah pengecualian di
  `storage/app/.gitignore`, pola sama dengan `forward_basket/`).
- Isi tiap baris: `feature_date`, `logged_at`, `ticker`, `variant`, `model_version`, `trained_at`, `direction`
  atau `regime`, `probabilities` (semua kelas), `atr14_pct`, `official10` (bool), `status` (`ok` / `data_unavailable`).
- `quant/prediction_api.py` `/predict`: **tambah** field `probabilities` (field lama tidak berubah).
- Fitur dibangun lewat jalur yang sama dengan halaman (`FeatureBuilderService`), bukan salinan rumus.
- Idempoten: kunci `(feature_date, ticker, variant)`; baris lama tidak pernah diubah.
- Sah hanya bila `feature_date` = penutupan terakhir dan dicatat sebelum 09:00 WIB hari bursa berikutnya.
  Di luar itu ditandai `late: true` dan tidak ikut dinilai. **Tidak ada isi mundur.**
- Jadwal di `routes/console.php`: cek tiap jam dengan pola `--if-stale`, hanya setelah salinan harga hari itu ada
  (`storage/app/serving_prices/refresh.json`).

**Penilai** `php artisan prediction:score-log` → `output/prediction_log/scorecard.json`:
- Hanya entri sah yang sudah punya 5 bar sesudah `feature_date`; harga masuk dan keluar dibaca dari salinan harga
  yang sama (konsisten untuk dividen/split).
- Definisi label (r = return 5 bar; metadata tidak menyimpan semuanya, jadi ditulis di sini):

  | Varian | Naik / turun / datar | Sumber di kode |
  |---|---|---|
  | `technical`, `technical_sentiment` | r ≥ +1,5% / r ≤ −1,5% / sisanya | `ExportPredictionResearchDatasetCommand` (`--threshold-v2`) |
  | `bumi_technical` | r ≥ +2,7% / r ≤ −2,7% / sisanya | `rebuild_prediction_research_dataset_v2.label_direction` |
  | `dewa_technical` | r > 0,5 × ATR14% / r < −0,5 × ATR14% / sisanya | `run_special_volatile_stock_research.py` |
  | `dewa_regime` | `move` bila \|r\| > 0,5%, selain itu `no_move` | `run_special_volatile_stock_research.py` |

  ATR14% memakai nilai pada `feature_date`, jadi pencatat harus ikut menyimpan `atr14_pct`. Bila kode ternyata
  berbeda dari tabel ini, berhenti dan laporkan.
- Per kelompok (10 resmi, saham lain, BUMI, DEWA): jumlah entri, jumlah tanggal, akurasi, porsi tiap kelas
  nyata, akurasi "selalu tebak kelas terbanyak", selisih akurasi rata-rata **per tanggal**, dan rata-rata return
  5 hari saat ditebak naik dikurangi rata-rata semua saham tanggal itu, dikurangi biaya 0,8%.
- **Tidak ada angka ringkasan sebelum 60 tanggal**; sebelum itu hanya "mengumpulkan data (n/60)".
- Evaluasi resmi pertama: setelah 60 tanggal (kira-kira Maret 2027).

**Selesai bila:** tes idempoten, tes entri terlambat dikecualikan, tes penilaian dengan harga buatan, tes
"angka disembunyikan sebelum 60 tanggal"; satu kali jalan nyata menghasilkan baris untuk semua saham aktif.

## 5. P1 — Benarkan yang salah (T2, T3, T5)

### P1a. Peringkat lintas saham berbeda antara latih dan pakai (T2)
- Latih V6A/V6B: `return_5d_cross_section_rank` dihitung di antara **10 saham resmi**
  (`ExportPredictionResearchDatasetCommand::applyCrossSectionalReturnRanks`).
- Pakai: dihitung di antara **semua** berkas harga (±130 saham).
- Dataset BUMI/DEWA hanya satu saham, jadi nilainya **selalu 0,5** saat latih.
- Perbaikan: saat melayani, V6A/V6B memakai peringkat di antara 10 saham resmi (saham di luar daftar: posisinya
  di antara 10 resmi + dirinya). Varian BUMI/DEWA dikirimi 0,5. Ekspor data latih tidak berubah.
- Selesai bila: tes membuktikan nilai serving = nilai ekspor untuk saham resmi pada tanggal yang sama; laporan
  menyebut berapa dari ±130 tebakan yang berubah karena perbaikan ini.

### P1b. Backtest BUMI/DEWA mengirim fitur kosong (T2)
- `BacktestService::technicalFeaturesForIndex` menimpa `market_regime_bullish` dan `regime_duration` dengan
  `null`. Pakai nilai dari pembangun fitur; jendela yang fiturnya tidak lengkap dilewati.
- Selesai bila: tes memeriksa payload ke model tidak berisi `null`.

### P1c. Klaim basi di kartu prediksi (T3)
- `resources/views/analytics/index.blade.php` menulis keras "macro F1 0.41, directional accuracy 0.51" dan
  "sudah dipromosikan … menang vs model lama" untuk DEWA. Hapus; ganti dengan status dari
  `retrain_history.jsonl` (entri terakhir per model).
- BUMI: latih ulang terakhir ditolak (macro-F1 0,331, di bawah acak 0,338). Kartu BUMI dan DEWA yang kandidat
  barunya ditolak diberi peringatan "tidak lolos evaluasi ulang, jangan dipakai".

### P1d. Tebakan lemah tampil seperti ajakan (T3)
- `resources/views/dashboard/partials/sidebar.blade.php`: "Bullish Support" tampil sebagai badge **BUY** hijau,
  "Warning" sebagai **SELL** merah. Ganti jadi "Model: naik / turun / datar", warna netral.
- Nama status internal tetap (dipakai tes dan backtest); hanya teks tampilan, lewat satu helper.
- Persentase keyakinan model disembunyikan dari halaman (Evaluasi, Analytics, Watchlist, Dashboard) — lihat D1.
  Nilainya tetap dicatat di log P0.
- Selesai bila: tes halaman tidak memuat "BUY"/"SELL" dari status model dan tidak memuat persentase keyakinan.

### P1e. Akurasi untuk 120 saham di luar daftar resmi (T5)
- Uji mundur: model dengan setelan V6A dilatih **hanya** pada 10 saham resmi, dinilai pada saham lain di jendela
  uji yang sama (`build_folds`, purge 5, min_train 252, test 126, 8 fold). Data dari T4.
- Lulus bila rata-rata (akurasi − porsi kelas terbanyak) ≥ 3 poin **dan** positif di ≥ 6 dari 8 fold.
- Gagal → untuk saham di luar 10 resmi halaman menampilkan "belum terbukti untuk saham ini" tanpa arah.
  (P0 tetap mencatat arahnya.)

### P1f. Model arah DEWA tidak bisa dinilai ulang (T5)
- Gradient boosting DEWA tidak ada di evaluasi ulang `quant/train_volatile_stock_models.py`, jadi gerbang tidak
  pernah punya skor. Tambahkan evaluasi walk-forward untuk algoritma itu. **Gerbang tidak diubah.**

## 6. Data beku untuk riset (T4)

- Daftar saham: semua kode di `idx_daily_summaries` (±965).
- Harga harian `period=max` lewat `quant/rebuild_yfinance_ohlcv.py` ke `quant/research_pred1/cache/`
  (di-gitignore). Dibekukan pada satu tanggal; catat SHA-256, jumlah saham berhasil/gagal, rentang tanggal.
- Keterbatasan yang wajib ditulis di setiap laporan: hanya saham yang **masih tercatat** pada 2026 (bias
  bertahan hidup; hasil cenderung terlalu bagus), dan harga Yahoo bisa salah pada aksi korporasi — laporkan
  jumlah lonjakan harian > 35% dan cara memperlakukannya (dikeluarkan dari label, bukan diperbaiki tangan).

## 7. P2 — Peringatan gejolak (T6) — aturan terkunci

- **Universe per tanggal t** (hanya data ≤ t): median nilai transaksi 20 hari ≥ Rp10 miliar, close ≥ Rp100,
  ≥ 252 bar riwayat.
- **Yang diprediksi:** |close(t+5)/close(t) − 1| ≥ 5% (bukan arahnya).
- **Dua kandidat saja:**
  - A (aturan sederhana): peringkat ATR14% di antara saham tanggal itu; 20% teratas = tinggi, 40% terbawah =
    rendah, sisanya sedang.
  - B (model): Random Forest setelan produksi dengan fitur V6A, dilatih walk-forward (purge 5), dipotong
    tingkat dengan porsi yang sama.
- B dipakai **hanya** bila frekuensi gerak besar di tingkat tinggi melebihi A minimal 3 poin pada ≥ 3 dari 4
  tahun. Selain itu pakai A (tanpa model).
- **Periode nilai:** 2023, 2024, 2025, 2026 (s/d beku). 2019–2022 untuk latih dan perkiraan awal.
- **Lulus** bila di setiap tahun: frekuensi(tinggi) ≥ 1,5 × frekuensi(semua) dan frekuensi(rendah) ≤ 0,75 ×
  frekuensi(semua).
- Angka frekuensi hanya boleh tampil bila tiap tahun frekuensi(tinggi) berada ±5 poin dari perkiraan 2019–2022;
  bila tidak, tampilkan tingkatnya saja.
- **Produk (hanya bila lulus):** `/rencana-trade` menampilkan "Gejolak 5 hari: tinggi / sedang / rendah" di
  dekat isian stop, dengan keterangan "bukan arah". Tidak mengubah hitungan lot.

## 8. P3 — Peringkat relatif di banyak saham (T7, T8) — aturan terkunci

**Pertanyaan:** bisakah model memilih saham yang 20 hari ke depan lebih baik **daripada saham lain**, tanpa
menebak arah pasar? Belum pernah diuji di ratusan saham (peringkat v4b/v5 hanya 10 saham, 5 hari). Satu
keunggulan yang pernah terbukti di proyek ini (keranjang momentum R6) juga berbentuk peringkat.

- **Universe per t:** median nilai transaksi 60 hari ≥ Rp5 miliar, close ≥ Rp100, ≥ 252 bar. Hanya data ≤ t.
- **Label:** posisi persentil return 20 hari ke depan di antara universe tanggal itu.
- **Fitur:** 13 fitur V6A (15 dikurangi `market_regime_bullish` dan `regime_duration`; peringkat return 5 hari
  dihitung di antara universe tanggal itu) ditambah return 60/120/250 hari, jarak dari tertinggi 252 hari,
  volatilitas 20 hari, log median nilai transaksi. Tidak ada fitur lain.
- **Model (satu):** `HistGradientBoostingRegressor(learning_rate=0.05, max_depth=3, max_iter=300,
  min_samples_leaf=200, random_state=42)`. Tidak ada pencarian setelan.
- **Latih:** dilatih ulang di awal tiap tahun uji dengan semua data sebelumnya, purge 20 hari bursa.
- **Pengembangan:** 2016–2022 (boleh dilihat). **Uji akhir terkunci: Jan 2023 – tanggal beku, dijalankan sekali.**
- **Portofolio:** tiap 20 hari bursa, 10 saham skor tertinggi, bobot sama; beli di open t+1, jual di open t+21.
  Saham yang pada t+1 terkunci auto reject atas (high = low dan open > close t) dilewati, diganti urutan
  berikutnya. Biaya 0,8% hanya untuk porsi yang diganti.
- **Pembanding:** (a) rata-rata sama bobot universe, (b) 1.000 portofolio acak 10 saham, (c) momentum polos:
  10 saham return 120 hari tertinggi dengan aturan sama, (d) IHSG.

**Lulus bila semua terpenuhi pada uji akhir, setelah biaya:**

| # | Syarat |
|---|---|
| G1 | rata-rata kelebihan per periode vs (a) > 0, batas bawah CI95 bootstrap blok > 0 |
| G2 | kelebihan vs (a) positif di ≥ 3 dari 4 tahun kalender |
| G3 | mengalahkan momentum polos (c): selisih rata-rata > 0 dan positif di ≥ 3 dari 4 tahun |
| G4 | persentil ≥ 95 terhadap portofolio acak |
| G5 | tetap > 0 setelah membuang 5 posisi terbaik |
| G6 | drawdown terdalam ≤ 35% (lihat D2) |

- **Tes kebocoran wajib (T7, sebelum uji akhir):** (1) mengubah harga sesudah t tidak mengubah fitur/universe di
  t; (2) label diacak pada data pengembangan → kelebihan mendekati nol; (3) jarak purge diperiksa di tiap fold.
- **Lulus →** hanya berarti "layak uji maju tanpa uang" minimal 12 bulan dengan protokol baru yang dikunci
  sebelum sinyal pertama. Bukan izin memakai uang asli.
- **Gagal →** tulis di `plan.md` dan tutup riset arah berbasis harga/volume. Jangan mengubah fitur, universe, atau
  setelan lalu mengulang pada data yang sama.
- Catatan daya uji: hanya ±47 periode; keunggulan kecil bisa tidak terbukti. Tetap dianggap tidak lulus.

## 9. P4 — Ditunda sampai datanya cukup (tidak dikerjakan sekarang)

| Ide | Pemicu untuk dibuka lagi |
|---|---|
| Sentimen berita sebagai fitur | ≥ 18 bulan dengan cakupan ≥ 70% (cakupan 2026 = 84% pada 10 saham resmi, 2025 baru 11%) |
| Arus asing | `idx_daily_summaries` ≥ 2 tahun (sekarang sejak Mei 2026) |
| Fundamental | ada data historis per tanggal rilis (sekarang hanya potret terkini) |

## 10. Keputusan user (sudah dijawab 7 Des 2026: pakai saran)

| # | Pertanyaan | Keputusan | Berlaku di |
|---|---|---|---|
| D1 | Sembunyikan persentase keyakinan model dari halaman? | **Ya, disembunyikan**: aturan proyek melarang angka peluang yang belum lolos uji kejujuran, dan di Fase S4 keyakinan tinggi justru merugi | T3 |
| D2 | Penurunan modal terdalam yang masih bisa diterima untuk P3? | **Maksimal 35%** (R6 ditolak di −54%) | T7 |

## 11. Cara kerja dan audit

**Worker, per tugas:** langkah 1–4 `WORKFLOW-CODEX.md`. Tulis laporan `reports/pred1_T<n>.md` berisi: file yang
berubah, perintah yang benar-benar dijalankan beserta keluarannya, hasil terhadap "Selesai bila", yang belum
diuji. Lalu berhenti (tanpa commit).

**Claude, per tugas:**
1. Diff hanya menyentuh cakupan tugas; larangan §2 dipatuhi; file milik job otomatis tidak berubah.
2. Menjalankan sendiri `php artisan test`, pint, tes Python, dan perintah di laporan; angka harus sama.
3. Kebocoran: fitur hanya memakai data ≤ t, purge benar, tidak ada tanggal uji yang ikut latih.
4. Aturan terkunci §4/§6–§8 dibandingkan baris per baris dengan kode.
5. Untuk perubahan tampilan: dicek di browser (desktop dan HP).
6. Lolos → Claude commit, push, catat di `plan.md` dan §12. Tidak lolos → daftar temuan dikembalikan ke worker.

**Prompt langkah 1 (ganti T1 dengan tugasnya):**

```text
Tujuan: kerjakan tugas T1 di laravel-app/docs/research/PRED1_PLAN_perbaikan_prediksi.md (baca seluruh file,
terutama §0 daftar yang tidak boleh diulang dan §2 Larangan, lalu §1 file wajib). Hanya T1.
Panggil explorer untuk menelusuri kode terkait tanpa mengubah file. Berdasarkan temuannya, jelaskan lokasi kode,
usulkan perubahan terkecil, dan sebutkan tes yang membuktikan setiap butir "Selesai bila". Bila ada isi plan yang
bertentangan dengan kode, laporkan dulu; jangan menebak. Tunggu persetujuan saya sebelum mengedit.
```

**Sesudah selesai, ke Claude cukup:** `audit PRED1 T1`.

### Mode berantai (dipilih user 7 Des 2026; menggantikan "satu tugas per chat" dan persetujuan per langkah)

Worker mengerjakan **T1 sampai T7** berurutan, Claude mengaudit sekali di akhir, baru T8 dijalankan.
T8 tetap di belakang audit karena uji akhirnya hanya boleh sekali: kalau mesinnya bocor, data uji sudah terpakai.
Entri log P0 yang dibuat kode yang ternyata cacat dinyatakan batal lewat amandemen protokol, tidak dihapus.

```text
Baca laravel-app/docs/research/PRED1_PLAN_perbaikan_prediksi.md seluruhnya (terutama §0, §1, §2, §11) dan
WORKFLOW-CODEX.md. Kerjakan tugas T1 sampai T7 berurutan sampai selesai. Anda sudah saya setujui untuk mengedit:
jangan berhenti menunggu persetujuan per langkah atau per tugas. JANGAN mengerjakan T8.

Sebelum mulai: bila belum ada, simpan keluaran `git status --short` ke laravel-app/reports/pred1_baseline_status.txt; file
yang sudah berubah di situ bukan milik Anda. Bila laravel-app/reports/pred1_progress.md sudah ada, lanjutkan dari sana dan
lewati tugas yang sudah selesai.

Per tugas: explorer menelusuri kode; implementasi perubahan terkecil; reviewer memeriksa diff dan tester
menjalankan tes; perbaiki temuannya; tulis laravel-app/reports/pred1_T<n>.md (file yang diubah, perintah yang benar-benar
dijalankan beserta keluarannya, hasil terhadap "Selesai bila", yang belum diuji); perbarui
laravel-app/reports/pred1_progress.md. Lalu lanjut ke tugas berikutnya.

Aturan: patuhi §2, tidak ada commit atau push. Aturan terkunci tidak boleh diubah. Hasil uji yang gagal adalah
hasil yang sah, laporkan apa adanya dan jangan cari setelan lain. Bila sebuah tugas terhalang atau plan
bertentangan dengan kode, catat di laporan, jangan menebak, lanjut ke tugas lain yang tidak bergantung padanya.
Di akhir, ringkas status T1–T7 lalu berhenti.
```

**Sesudah selesai, ke Claude cukup:** `audit PRED1 T1-T7`.

## 12. Log dan amandemen

- 7 Des 2026: plan ditulis (belum ada kode yang berubah).
- 7 Des 2026: user menyetujui D1 (persentase keyakinan disembunyikan) dan D2 (drawdown maksimal 35%). Tidak ada
  aturan uji yang berubah; tidak ada tugas yang masih menunggu keputusan.
- 7 Des 2026: user memilih mode berantai (§11): T1–T7 tanpa jeda, audit sekali di akhir, T8 setelah audit.
- 7 Des 2026: audit T1–T7 (`reports/pred1_audit.md`). T1, T2, T4–T7 lolos dan di-commit. T3 dikembalikan
  (Dashboard menampilkan "Model: datar" tanpa memanggil model; teks "Bullish Support" masih ada di Analytics).
  P2 gagal gerbang. T8 boleh dijalankan sekali, tanpa mengubah `p3_ranking.py`.
- 8 Des 2026: audit T3 perbaikan dan T8. T3 lolos. T8 dijalankan; **P3 tidak lulus** (G1, G3, G6). Riset arah
  berbasis harga/volume ditutup. T1–T8 selesai; yang berjalan tinggal pencatatan tebakan harian (T1).

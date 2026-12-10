# Dokumen skripsi (arsip)

Dipindahkan dari README pada 10 Desember 2026. Proyek ini berawal sebagai skripsi Sistem Informasi
dengan nama Sentimena; skripsinya sudah selesai dan proyek dilanjutkan sebagai KeySignal. Isi di bawah
adalah catatan asli masa skripsi, sebagian sudah tidak menggambarkan keadaan sekarang.

## Konteks Skripsi
Proyek ini merupakan implementasi sistem untuk penelitian skripsi bertema **analisis sentimen berita saham dan pemanfaatannya sebagai pendukung keputusan investasi pada saham IDX**. Fokus utama penelitian adalah membangun aplikasi yang mampu mengumpulkan berita saham, memberi label sentimen, menghubungkan sentimen dengan data harga, lalu menyajikan hasilnya dalam bentuk dashboard, evaluasi, dan simulasi pendukung keputusan.

Secara akademik, sistem ini dapat diposisikan sebagai:
- **Objek penelitian**: aplikasi dashboard analisis sentimen berita saham Indonesia.
- **Masalah yang dikaji**: investor membutuhkan ringkasan berita, sentimen, dan indikator teknikal agar proses pemantauan saham lebih terstruktur.
- **Pendekatan solusi**: kombinasi agregasi berita multi-sumber, hybrid sentiment engine, analisis hubungan sentimen-harga, ranking teknikal, dan backtest terbatas.
- **Output penelitian**: sistem web, hasil evaluasi sentimen, laporan evaluasi model, backtest DSS, serta artefak eksperimen pada folder `output/`.

## Tujuan Penelitian
1. Merancang dan membangun aplikasi web untuk mengelola berita, data saham, watchlist, evaluasi, dan trade journal.
2. Mengimplementasikan analisis sentimen berbasis hybrid rule-based dan optional Python API untuk berita saham Indonesia.
3. Menguji hubungan antara sentimen berita dan pergerakan harga menggunakan korelasi, lag analysis, event study, dan backtest DSS.
4. Menyediakan panel ranking teknikal sebagai alat bantu riset untuk memantau kandidat saham berdasarkan horizon jangka pendek.

## Batasan Penelitian
- Sistem ditujukan untuk kebutuhan riset dan edukasi, **bukan rekomendasi investasi final**.
- Kualitas hasil sangat bergantung pada kelengkapan data berita, harga saham, konfigurasi sumber berita, dan periode pengujian.
- Model prediksi/ranking teknikal masih bersifat baseline penelitian; hasil evaluasi tidak boleh dianggap sebagai jaminan profit.
- Integrasi Python/FastAPI bersifat opsional karena aplikasi Laravel tetap memiliki fallback baseline saat service Python tidak aktif.

## Catatan Kesiapan Skripsi
- README ini sudah memuat fitur, stack, instalasi, konfigurasi, command evaluasi, arsitektur, dan narasi pendukung skripsi.
- Bagian yang sebaiknya dilengkapi sebelum sidang: screenshot halaman utama, diagram arsitektur, ERD/database schema, flowchart proses analisis sentimen, contoh hasil evaluasi, dan penjelasan dataset/periode data yang dipakai.
- Jika digunakan untuk lampiran skripsi, sertakan artifact dari `output/`, contoh command evaluasi, serta tabel hasil uji yang sesuai dengan bab pengujian.

## Matriks Fitur, Implementasi, dan Bukti Pengujian
| Fitur | File Utama | Test/Artifact Bukti |
|-------|-----------|---------------------|
| Auth + Role | `app/Http/Middleware/AdminMiddleware.php` | `tests/Feature/AdminMiddlewareTest.php` |
| Hybrid Sentiment | `app/Services/Sentiment/HybridSentimentAnalyzer.php` | `tests/Unit/SentimentAnalyzerTest.php` |
| Analytics | `app/Services/Analytics/SentimentPriceAnalyticsService.php` | `tests/Feature/AnalyticsPageTest.php`, `tests/Unit/SentimentPriceAnalyticsServiceTest.php` |
| Decision Support | `app/Services/Analytics/DecisionSupportService.php` | `tests/Unit/DecisionSupportServiceTest.php`, `tests/Feature/EvaluationReportTest.php` |
| Ranking Teknikal | `app/Services/Prediction/ResearchRankingService.php` | `tests/Unit/ResearchRankingServiceTest.php` |
| Paper Trading Log | `app/Services/PaperTrading/PaperTradingLogService.php` | `tests/Unit/PaperTradingLogServiceTest.php` |
| Model Prediksi v5 | `quant/prediction_api.py` | `output/prediction_research/baseline_v5_ranking_scorecard.json` |
| Walk-Forward Eval | `quant/train_prediction_models.py` | `output/prediction_research/model_comparison_v3.txt`, `output/prediction_research/model_comparison_v4b.txt`, `output/prediction_research/model_ranking_v5.txt`, `output/prediction_research/v6a_baseline_decision.md` |

## Status Riset Sentimen
- Roadmap resmi saat ini menempatkan proyek pada `technical_prediction_research` lane, bukan strategy promotion path.
- Audit sentimen di UI saat ini terutama mengukur konsistensi internal IndoBERT terhadap baseline rule-based, distribusi label, disagreement, dan coverage berita.
- Untuk prediction research, fitur sentimen belum menjadi driver utama karena coverage efektif historis sangat rendah dibanding total baris dataset teknikal.
- Implikasi praktisnya: sentimen tetap berguna untuk layer informasi, monitoring berita, dan evaluasi kualitas artikel, tetapi baseline ranking/prediction saat ini lebih bertumpu pada fitur teknikal.
- Paper trading, retest, dan strategy promotion claim tetap tidak terbuka otomatis hanya karena hasil prediction research atau ranking membaik.

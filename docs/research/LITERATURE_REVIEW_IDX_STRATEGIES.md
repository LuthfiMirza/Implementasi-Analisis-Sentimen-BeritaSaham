# Tinjauan Literatur — Strategi yang Pernah Diklaim Untung di Bursa Indonesia

> **Ditulis**: 3 Desember 2026. Sumber: jurnal/skripsi/paper yang bisa ditemukan lewat pencarian web (abstrak &
> ringkasan; sebagian besar teks penuh BELUM dibaca). Dibandingkan dengan hasil riset internal proyek ini.
> **Bukan saran investasi.** Tujuannya memilih hipotesis mana yang layak diuji berikutnya dengan protokol terkunci.

## Ringkasan satu paragraf

Tidak ada strategi yang buktinya kuat dan konsisten di IDX setelah biaya transaksi dan koreksi *data snooping*.
Bukti terkuat (paper peer-review, sampel luas) ada di tiga tempat: **(1) pembelian bersih asing** berkaitan dengan return
lebih tinggi, **(2) post-earnings announcement drift (PEAD)** — harga masih bergerak searah kejutan laba sampai ~30 hari,
**(3) efek sekitar tanggal cum-dividen** (naik sebelum cum, turun setelah ex). Analisis teknikal/pola chart dan
bandarmologi: bukti lemah atau tidak ada. Ini sejalan dengan temuan internal kita.

## Tabel bukti

| Strategi / anomali | Apa kata literatur | Kekuatan bukti | Hasil riset internal kita |
|---|---|---|---|
| **Momentum harga** (beli pemenang 3–12 bln) | Campur. Momentum harga klasik cenderung **rugi** di IDX 2000–2015; *style momentum* (ukuran & B/M) +2–2,6%/bln (Mosii & Wibowo). Momentum 52-minggu positif tapi **di bawah IHSG** (LQ45 2012–2016). Momentum industri 2014–2023: alfa ada tapi tidak signifikan di satu versi. | Sedang, tidak konsisten | R6 keranjang 10 saham momentum + filter IHSG: unggul vs IHSG & acak tapi DD −54% → TIDAK LAYAK. Paper forward test berjalan. |
| **Filter tren pasar** (MA50 > MA200) | Literatur umum (global) mendukung sebagai pengurang risiko, bukan sumber untung. | Sedang (global) | Terbukti memotong DD ~setengah. Dipakai sebagai rem. |
| **Aturan teknikal** (MA cross, breakout, RSI, pola) | Studi 2023 ribuan aturan, pasar maju & berkembang: **tidak ada yang lolos koreksi data snooping**. Asia Tenggara: **setelah biaya, sebagian besar aturan tidak menghasilkan return bersih**. Review ±100 studi: hasil positif sering karena snooping, pemilihan aturan setelah kejadian, biaya. | **Kuat (melawan)** | Semua aturan entry intraday gagal; pola Lab tidak unggul vs beli acak; DD1 gagal di data independen; R5 trend following 4 saham tidak layak. |
| **Bandarmologi / broker summary** | Hampir semua sumber praktisi/vendor. Penelitian yang ada: contoh 1 saham atau skripsi tanpa uji out-of-sample. Sumber praktisi sendiri mengakui broker summary "tidak memberi sinyal buy/sell". | **Sangat lemah** | Tekanan jual-beli (proksi) tidak membedakan trade untung/rugi. buying-pressure dibuang karena gagal OOS. |
| **Pembelian bersih asing** | Rudiawarni, Sulistiawan & Sergi (*Economic Modelling* 2024, 2016–2021, firm-level): net buy asing → excess return lebih tinggi (pasar tipis, asimetri informasi). Studi lain: nol / arah terbalik (return menarik asing). | **Paling kuat di daftar ini**, tapi belum direplikasi | Data asing kita baru sejak 2026-05-29 (±127 hari): cukup untuk uji awal, belum cukup untuk kesimpulan. **BELUM diuji sebagai sinyal.** |
| **PEAD** (drift setelah laporan laba) | Skripsi (data Bloomberg): kuintil teratas +8,3% dalam 1 bulan. Paper lain: drift sampai 30 hari; respons pasar telat. Efisiensi beda antar sektor. | Sedang (beberapa studi searah, sebagian skripsi) | **BELUM diuji** — butuh data tanggal & angka laporan keuangan kuartalan. |
| **Sekitar cum-dividen** | 2014–2016 semua pembayar dividen: abnormal return positif signifikan di tanggal cum. Paper 2018–2025: positif sebelum cum, negatif setelah ex. **Tapi LQ45 (2017): tidak signifikan.** | Sedang, lemah di saham besar | **BELUM diuji** — butuh kalender dividen. |
| **Kontrarian / overreaction** | Untung di horizon 6–36 bulan (BEJ 1994–2003); LQ45 2003–2007 tidak ada; IDX80 saat COVID ada. | Lemah, horizon panjang | Pola A "jenuh jual" sedang paper forward test (20 hari). |
| **Efek ukuran (small cap)** | Campur: review bilang ada; LQ45 2015–2017 & perbankan: tidak ada. | Lemah | Tidak diuji langsung. Saham kecil = likuiditas & manipulasi tinggi. |
| **Efek kalender** (Januari, Senin) | Banyak skripsi, hasil saling bertentangan; LQ45 2018–2021: efek Januari tidak ada. | Lemah | Tidak diuji. |
| **IPO** | Underpricing rata-rata 16–37% di hari awal (hanya untuk yang dapat jatah di harga IPO). Jangka panjang: **median return 1 tahun −22,5%** (IPO 2022–2025); makin tinggi return awal, makin buruk kinerja jangka panjang. | Sedang | Tidak diuji. Implikasi: membeli setelah IPO ARA berturut-turut berisiko. |
| **Masuk indeks LQ45** | Abnormal return positif sekitar pengumuman — tapi sampel 2001. | Lemah/basi | Tidak diuji. |

## Konteks investor ritel

- Kutipan sekunder data OJK 2023: ritel ±67% transaksi saham, **>58% rugi dalam 3 tahun pertama** (sumber asli belum dicek).
- Survei 115 investor ritel IDX: makin parah manipulasi, makin besar kerugian ritel.
- Pembanding luar negeri: SEBI India — 89% trader ritel F&O rugi (FY2021-22).

## Rekomendasi (urut prioritas)

1. **Berhenti menambah pola chart / aturan teknikal baru.** Literatur dan 10+ uji internal kita sama-sama bilang ini
   tidak lolos setelah biaya dan koreksi multiple testing. Setiap pola baru hanya menambah risiko data snooping.
2. **Uji sinyal pembelian bersih asing** (data sudah ada, sejak Mei 2026). Protokol dikunci dulu: definisi net buy
   (mis. net buy asing 5 hari / nilai transaksi), universe likuid, entry close besok, tahan 5/10/20 hari, biaya 0,8%,
   pembanding beli acak, 1 konfigurasi saja. Data ±6 bulan → anggap uji eksploratif, lanjut forward test.
3. **PEAD** — kandidat terkuat kedua, tapi butuh data laba kuartalan + tanggal rilis (IDX/IDN Financials). Kerjakan
   kalau sumber data yang andal tersedia.
4. **Cum-dividen** — butuh kalender dividen; literatur bilang efeknya hilang di saham besar (LQ45), jadi ekspektasi kecil.
5. **Inti portofolio tetap sederhana**: indeks/keranjang terdiversifikasi + filter tren IHSG sebagai rem risiko.
   Paper forward test yang sudah jalan (FWD-R6/R6A, pola A/B, tanda manual) diteruskan sampai jadwal evaluasinya.

Semua kandidat di atas mengikuti aturan proyek: protokol ditulis & dikunci sebelum melihat hasil, walk-forward / data
independen, biaya dihitung, dibandingkan dengan beli acak, dan hasil negatif tetap dicatat.

## Sumber

Momentum
- [Mosii & Wibowo — The Profitability of Momentum Strategies: A Study of Indonesian Stock (ICMR)](https://scholarhub.ui.ac.id/icmr/vol11/iss1/3/)
- [Empirical Tests of the Existence of Industry Momentum on the IDX (ICMR vol 16)](https://scholarhub.ui.ac.id/icmr/vol16/iss2/5/)
- [Exploring overnight momentum: Evidence from the Indonesian stock market](https://businessperspectives.org/journals?controller=pdfview&item_id=25049&task=download)
- [Performance Evaluation of Momentum Strategy (Atlantis Press)](https://download.atlantis-press.com/article/55914322.pdf)
- [The Momentum Strategy of Small Foreign Investors in the IDX (JAFEB)](https://koreascience.kr/article/JAKO202106438543331.page)

Analisis teknikal
- [The predictive ability of technical trading rules: developed and emerging equity markets (2023)](https://link.springer.com/article/10.1007/s11408-023-00433-2)
- [Performance of technical trading rules: evidence from Southeast Asian stock markets](https://www.ncbi.nlm.nih.gov/pmc/articles/PMC4583561/)
- [Park & Irwin — The Profitability of Technical Analysis: A Review](https://farmdoc.illinois.edu/assets/marketing/agmas/AgMAS04_04.pdf)

Asing
- [Rudiawarni, Sulistiawan & Sergi (2024) — net purchase by foreign investors, Economic Modelling](https://www.sciencedirect.com/science/article/abs/pii/S0264999324000865)
- [The Nexus of Foreign Capital Flows and Stock Index: Evidence from Indonesia](https://www.researchgate.net/publication/396566533_The_Nexus_of_Foreign_Capital_Flows_and_Stock_Index_Evidence_from_Indonesia)
- [Foreign net buy, ROE, harga saham (Gemah Ripah 2026)](https://aksiologi.org/index.php/gemahripah/article/view/2852)

PEAD, kontrarian
- [Tanuri — Post-Earnings-Announcement Drift in Indonesia](https://scholarship.claremont.edu/cmc_theses/3400/)
- [Examining the Information Efficiency of Indonesia Equity Market: Earnings Announcements](https://econjournals.com/index.php/ijefi/article/view/16797)
- [PEAD — earnings surprise & likuiditas, BEI 2017–2019 (UGM)](https://etd.repository.ugm.ac.id/penelitian/detail/204786)
- [Profitabilitas Strategi Kontrarian di BEI](https://jmm.unram.ac.id/index.php/jurnal/article/view/657)
- [Overreaction IDX80 saat COVID-19](https://www.researchgate.net/publication/358602728_Overreaction_Behavior_Analysis_on_IDX80_Stocks_During_Bearish_Market_Conditions_Study_IDX_During_the_Covid-19_Pandemic)
- [Overreaction Anomaly LQ-45](https://paperswithbacktest.com/strategies/overreaction-anomaly-in-indonesia-stock-exchange-case-study-of-lq-stocks)

Dividen, indeks, IPO
- [Stock Price Reactions Around Cum-Dividend Date in IDX](https://journal.stie-mce.ac.id/index.php/jabminternational/article/view/318)
- [Stock Price Behavior Around Cum-Dividend Date of Indonesia Blue Chips](https://www.researchgate.net/publication/340002106_STOCK_PRICE_BEHAVIOR_AROUND_CUM-DIVIDEND_DATE_OF_INDONESIA_BLUE_CHIPS_STOCKS)
- [Dividend-Timing Strategy and Market Performance (Indonesia)](https://www.researchgate.net/publication/401425675_Dividend-Timing_Strategy_and_Market_Performance_Evidence_From_Indonesian_Listed_Companies)
- [Pengujian kandungan informasi masuk indeks LQ45](https://journal.umy.ac.id/index.php/ai/article/view/1041)
- [Post-IPO Stock Price Performance IDX 2022–2025](https://ejournal.45mataram.ac.id/index.php/economina/article/view/2341)
- [IPOs Underpricing and Long-term Underperformance in Indonesia](https://www.academia.edu/43217299/IPOs_Underpricing_and_Long_term_Underperformance_in_Indonesia)

Anomali umum, bandarmologi, ritel
- [Fenomena Anomali Pasar dan Perilaku Investor di Indonesia](https://www.researchgate.net/publication/397781403_Fenomena_Anomali_Pasar_dan_Perilaku_Investor_dalam_Aktivitas_Perdagangan_Saham_di_Indonesia)
- [Size Effect Anomaly — LQ45 2015–2017](https://www.researchgate.net/publication/381263767_Analysis_of_Size_Effect_Anomaly_in_the_Indonesian_Stock_Exchange_A_Study_of_L-45_Companies_for_the_Period_of_2015-2017)
- [Penggunaan Broker Summary sebagai Keputusan (skripsi UIN Walisongo)](https://eprints.walisongo.ac.id/29320/1/Skripsi_2002036075_Syahsyah_Barrun_Adiviasari.pdf)
- [Prediksi saham syariah: fundamental, teknikal, bandarmology (Random Forest)](https://www.researchgate.net/publication/393336069_PREDIKSI_HARGA_SAHAM_SYARIAH_INDONESIA_BERDASARKAN_ANALISIS_FUNDAMENTAL_TEKNIKAL_DAN_BANDARMOLOGY_MENGGUNAKAN_METODE_RANDOM_FOREST)
- [International Journal Quantum Management Review (kutipan data OJK ritel)](https://internationaljournal.lap4bangsa.org/index.php/ijqmr/article/download/96/81)
- [SEBI: 89% retail F&O traders lost money](https://www.business-standard.com/amp/article/markets/sebi-study-suggests-89-retail-traders-in-equity-f-o-suffered-losses-123012501466_1.html)

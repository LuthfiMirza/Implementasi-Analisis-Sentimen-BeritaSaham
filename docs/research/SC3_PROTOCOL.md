# SC3 — Protokol Studi Efek Berita, Mood Pasar & Korelasi Komoditas

> **Dikunci & di-commit**: 8 Desember 2026, **sebelum** command `news:sc3-effect` dijalankan dan sebelum hasil event study dilihat.
> **Sifat**: Riset informasi murni (hanya membaca database; hasil disimpan ke `storage/app/sc3/`, tanpa tabel baru, tanpa saran beli, tanpa angka peluang menang).

---

## 1. Tujuan & Pertanyaan Uji

Mengukur secara jujur apakah sentimen berita saham di database `news_articles` memiliki efek prediktif terhadap *abnormal return* saham setelah berita terbit (tanpa *lookahead*), atau apakah berita sekadar mengekor pergerakan harga yang sudah terjadi sebelumnya.

Selain studi kejadian (*event study*), SC3 menyajikan dua informasi deskriptif:
1. **Mood Pasar Harian**: porsi berita positif, netral, dan negatif beserta jumlah artikel unik per hari (gambaran suasana pemberitaan, **bukan sinyal**).
2. **Korelasi Komoditas ke Saham Terkait**: korelasi Pearson return harian pada hari yang sama ($t$) dan *lag* 1 hari komoditas ($t-1 \to t$) hanya untuk komoditas berjangka yang memiliki sumber harga harian jelas & mutakhir (`GC=F` Emas, `BZ=F` Minyak Brent, `CL=F` Minyak WTI, `HG=F` Tembaga via Yahoo Finance). Batubara, Nikel, dan CPO tidak memiliki feed harian gratis yang utuh di Yahoo sehingga **tidak ditampilkan** (tidak dikarang).

---

## 2. Pemeriksaan Awal Struktur Data (Tanpa Mengintip Return)

Sebelum mengunci aturan, struktur `news_articles` dan `idx_daily_summaries` diperiksa:
1. `idx_daily_summaries` resmi (mengabaikan `source = 'yahoo_live_sync'`) tersedia sejak `2026-05-29` (133 hari bursa s/d `2026-12-07`). `data/stocks/IHSG.csv` berhenti di Juli 2026 sehingga **tidak dipakai** sebagai pembanding utama.
2. **Zona waktu `published_at` di `news_articles` tidak seragam antar-penyedia**:
   - `google_news_rss`, `currents`, `gnews`, `newsapi` menyimpan nilai `Carbon::parse(...)` berzona `UTC` langsung ke kolom `DATETIME` MySQL tanpa konversi ke `Asia/Jakarta` (dibuktikan dari `raw_payload.published` `+0000` / `Z` yang angkanya identik dengan kolom `published_at`). Artinya waktu terbit sebenarnya dalam WIB adalah **`published_at + 7 jam`**.
   - `rss_local`, `business_site_search`, `ojk_rss`, `idx_disclosure`, `emitentrust` sudah disimpan langsung dalam **`Asia/Jakarta` (WIB)**.
3. **Jam tidak diketahui (tanggal saja)**:
   - Pada penyedia WIB (`business_site_search`, `ojk_rss`), artikel bertanggal saja tersimpan dengan jam tepat `00:00:00` WIB (386 baris sejak 29 Mei 2026).
   - Pada `google_news_rss` (tersimpan UTC), artikel arsip Google News yang hanya memiliki tanggal (default `07:00:00 GMT` atau `08:00:00 GMT` di feed Google) tersimpan tepat pukul `07:00:00` atau `08:00:00` UTC (berdetik `:00:00` pada menit `00`), terutama pada baris backfill (`DATE(created_at) > DATE(published_at)`).
4. **Anomali tanggal rusak (`published_at > created_at`)**: ditemukan 199 baris (mayoritas `business_site_search` lama yang salah mem-parsing format tanggal `MM/DD` vs `DD/MM`, sehingga `published_at` tertulis berbulan-bulan setelah `created_at`). Artikel seperti ini wajib **dikeluarkan** dari event study agar tidak menimbulkan *lookahead* palsu.

---

## 3. Aturan Studi Kejadian (Dikunci Sebelum Uji)

### 3.1. Penyaringan Artikel & Normalisasi Waktu WIB
1. Hanya artikel dengan `stock_id IS NOT NULL`, `sentiment_label IN ('positive', 'neutral', 'negative')`, dan `published_at IS NOT NULL`.
2. **Anti-lookahead tanggal rusak**: buang artikel apabila `published_at` (setelah dinormalisasi ke WIB) melampaui `created_at` (WIB) lebih dari **15 menit** (toleransi selisih jam server kecil), karena artikel tidak mungkin terbit sesudah diambil.
3. **Konversi ke WIB (`pub_wib`)**:
   - Penyedia UTC (`google_news_rss`, `currents`, `gnews`, `newsapi`): `pub_wib = published_at + 7 jam`.
   - Penyedia lainnya: `pub_wib = published_at` (sudah WIB).
4. **Deteksi jam tidak diketahui (`time_unknown`)**:
   - `TIME(published_at) == '00:00:00'` (pada penyedia mana pun), **atau**
   - Penyedia `google_news_rss` dengan `TIME(published_at) IN ('07:00:00', '08:00:00')` (penanda tanggal-saja `07:00/08:00 GMT` dari indeks arsip Google News).
   - Sesuai aturan: artikel dengan `time_unknown = true` **diperlakukan seperti terbit setelah pasar tutup (`> 16:00 WIB`)** pada tanggal kalender `pub_wib`, sehingga masuk ke hari bursa **berikutnya** (tidak pernah dianggap terbit sebelum tutup hari itu).

### 3.2. Deduplikasi Artikel Ganda / Mirip
Sebelum diagregasi menjadi kejadian maupun mood pasar harian:
- Untuk saham yang sama (atau kelompok makro yang sama pada mood harian) dalam jendela tanggal kalender yang sama, judul dinormalisasi (huruf kecil, buang nama media di belakang tanda ` - `, buang tanda baca, ambil kata $\ge 3$ huruf).
- Dua artikel dianggap **ganda/mirip** bila memiliki kunci judul ternormalisasi yang sama, `source_url` yang sama, atau kemiripan Jaccard himpunan kata judul $\ge 0{,}65$. Hanya artikel dengan waktu terbit paling awal yang dipertahankan.

### 3.3. Pemetaan ke Hari Kejadian (`event_date`, $t_0$) & Agregasi Unit Kejadian
1. Misalkan kalender hari bursa resmi IDX adalah $D = (d_1 < d_2 < \dots < d_M)$ dari `idx_daily_summaries` dengan `source <> 'yahoo_live_sync'`.
2. Untuk sebuah artikel dengan tanggal kalender WIB $c = \text{DATE}(\text{pub\_wib})$:
   - Bila $c \in D$ (hari bursa), `time_unknown == false`, dan $\text{TIME}(\text{pub\_wib}) \le \text{16:00:00}$, maka **hari kejadian** $t_0 = c$.
   - Selain itu (terbit $> \text{16:00:00}$ WIB, `time_unknown == true`, atau $c \notin D$ hari Sabtu/Minggu/libur bursa), maka **hari kejadian** $t_0$ adalah **hari bursa pertama di $D$ yang $> c$**.
   - Artikel yang $t_0$-nya jatuh sebelum dimulainya data EOD resmi (`2026-05-29`) atau belum memiliki hari bursa $t_0$ di $D$ tidak masuk event study.
3. **Unit kejadian = `(saham, hari bursa t_0)`** (bukan per artikel):
   - Hitung jumlah artikel unik positif ($n_+$), negatif ($n_-$), dan netral ($n_0$) pada `(saham, t_0)`.
   - Klasifikasi arah kejadian pada `(saham, t_0)`:
     - **Kejadian Positif**: $n_+ > n_-$ (selisih bersih positif).
     - **Kejadian Negatif**: $n_- > n_+$ (selisih bersih negatif).
     - **Netral / Campuran**: $n_+ = n_-$ (tidak masuk kelompok uji Positif maupun Negatif, dicatat jumlahnya sebagai transparansi).

### 3.4. Pengukuran Return Berantai & Abnormal Return
Misalkan $t_0 = d_idx$ adalah indeks hari kejadian di kalender bursa resmi $D$:
1. **Return Setelah Kejadian (Tanpa Lookahead — Jendela Utama Uji)**:
   - Masuk pada harga **`open` hari bursa pertama SETELAH hari kejadian**, yakni $d_{idx+1}$ ($\text{open}_{idx+1}$).
   - Penanganan `open = 0` pada hari ada transaksi (`volume > 0`): persis seperti `RaporEvaluatorService::fillMissingOpens`, diisi dari rasio `close_idx * (open_yahoo / close_yahoo)` pada tanggal yang sama (dari `stock_prices` non-`seed`/non-`command`); bila tetap `<= 0` atau `volume == 0`, ditandai `tidak_terisi` dan tidak diikutkan pada horizon tersebut (jumlahnya dilaporkan).
   - Untuk horizon $H \in \{1, 3, 5\}$ hari bursa (keluar pada `close` hari $d_{idx+H}$):
     $$R_{i, t_0}^{(+H)} = \left( \frac{\text{Close}_{i, idx+1}}{\text{Open}_{i, idx+1}} \times \prod_{k=2}^{H} \frac{\text{Close}_{i, idx+k}}{\text{Previous}_{i, idx+k}} - 1 \right) \times 100\%$$
   - Bila salah satu hari pada $d_{idx+1} \dots d_{idx+H}$ hilang/suspensi, horizon itu tidak terhitung (dilaporkan, tidak ditebak).
2. **Return Pra-Kejadian & Hari Kejadian (Pemeriksaan Apakah Berita Mengekor Harga)**:
   - **Hari kejadian ($t_0$, 1 hari close-to-close)**:
     $$R_{i, t_0}^{(0)} = \left( \frac{\text{Close}_{i, idx}}{\text{Previous}_{i, idx}} - 1 \right) \times 100\%$$
   - **3 hari bursa sebelum hari kejadian ($t_{-3} \dots t_{-1}$, yakni $d_{idx-3}$ s/d $d_{idx-1}$)**:
     $$R_{i, t_0}^{(-3)} = \left( \prod_{k=idx-2}^{idx-1} \dots \Rightarrow \prod_{m=idx-3}^{idx-1} \frac{\text{Close}_{i, m}}{\text{Previous}_{i, m}} - 1 \right) \times 100\%$$
3. **Pembanding Pasar & Abnormal Return**:
   - Kelompok **saham likuid** pada $t_0$ didefinisikan tanpa *lookahead*: seluruh saham di `idx_daily_summaries` yang memiliki rata-rata nilai transaksi (`value`) 20 hari bursa $\le t_0$ minimal **Rp5 miliar** (sama dengan SC2).
   - Untuk setiap jendela $w \in \{-3, 0, +1, +3, +5\}$ pada tanggal kejadian $t_0$, hitung **median return** dari seluruh saham likuid pada jendela tanggal yang persis sama: $M_{t_0}^{(w)} = \text{median}_{j \in \text{Likuid}(t_0)} R_{j, t_0}^{(w)}$.
   - **Abnormal Return (AR)**:
     $$AR_{i, t_0}^{(w)} = R_{i, t_0}^{(w)} - M_{t_0}^{(w)}$$

### 3.5. Pembanding Placebo (Tanggal Acak Saham yang Sama)
- Untuk setiap kejadian `(saham i, t_0)` di kelompok uji (Positif / Negatif), ditarik **1 tanggal bursa acak $t_{\text{placebo}}$** secara deterministik (seed tetap `SHA-256("SC3_PLACEBO_V1" | group | ticker | t_0 | Urutan)`) dari himpunan hari bursa saham $i$ yang **tidak memiliki berita sama sekali** pada saham $i$ dan memiliki data return lengkap untuk horizon tersebut.
- Dilaporkan rata-rata $AR$ kejadian nyata, rata-rata $AR$ placebo, dan selisihnya.

### 3.6. Inferensi Klaster Tanggal, Koreksi Uji Berganda & Gerbang Kejujuran
1. **Cluster Bootstrap per Tanggal Kejadian (95% CI & nilai-$p$ dua sisi)**:
   - Karena banyak saham mengalami berita pada hari bursa yang sama, pengamatan dalam satu tanggal berkorelasi silang (*cross-sectional correlation*).
   - Unit *resampling* adalah **tanggal kejadian $t_0$** (klaster): misalkan ada $C$ tanggal kejadian unik pada suatu kelompok. Dilakukan $B = 1.000$ replikasi bootstrap dengan menarik $C$ tanggal secara acak dengan pengembalian (seed tetap `20261208`), lalu menghitung rata-rata tertimbang kejadian dari klaster terpilih.
   - Dari sebaran bootstrap diperoleh **Interval Keyakinan 95%** (persentil ke-2,5 dan ke-97,5) serta kesalahan baku klaster $SE_{\text{cluster}}$ untuk menghitung statistik $z = \overline{AR} / SE_{\text{cluster}}$ dan nilai-$p$ dua sisi.
2. **Pembagian Periode (Stabilitas Waktu)**:
   - Seluruh rentang tanggal kejadian $D$ yang punya kejadian dibagi dua pada titik tengah urutan hari bursa menjadi **Separuh Awal** dan **Separuh Akhir**. Rata-rata $AR$ dihitung terpisah pada kedua paruh.
3. **Kelompok yang Diuji & Koreksi Uji Berganda (Benjamini–Hochberg / Holm-Bonferroni)**:
   - Kelompok utama yang diuji pada horizon pasca-kejadian $+1, +3, +5$ adalah:
     - Seluruh saham — Berita Positif (3 horizon)
     - Seluruh saham — Berita Negatif (3 horizon)
     - Per Sektor (`COALESCE(screener_sector, sector)`) — Berita Positif / Negatif **hanya untuk pasangan `(sektor, arah)` yang memiliki sampel selesai $N \ge 30$** (tiap pasangan punya 3 horizon).
   - Seluruh $K$ pengujian pasca-kejadian tersebut dikoreksi serentak dengan prosedur **Holm–Bonferroni** pada taraf keluarga $\alpha = 0{,}05$ (lebih ketat dan berlaku untuk struktur ketergantungan apa pun antar-uji).
4. **Aturan Vonis Ketat ("Ada" vs "Tidak Terbukti")**:
   - Sebuah kelompok pada horizon $+H$ hanya boleh diberi label **"Efek terbukti & melampaui biaya"** apabila **KETIGA** syarat berikut terpenuhi sekaligus:
     1. **Lolos koreksi uji berganda**: $p_{\text{Holm}} < 0{,}05$ (dari $SE$ klaster tanggal) dan sampel selesai $N \ge 30$ (serta minimal 10 tanggal klaster).
     2. **Konsisten antar-paruh waktu**: tanda rata-rata $AR$ pada Separuh Awal dan Separuh Akhir **searah** (keduanya $> 0$ untuk klaim positif, atau keduanya $< 0$ untuk klaim negatif) dan searah dengan rata-rata keseluruhan.
     3. **Melampaui biaya transaksi**: $|\overline{AR}| > 0{,}80\%$ (biaya pulang-pergi 0,8%).
   - Bila lolos (1) dan (2) tetapi $|\overline{AR}| \le 0{,}80\%$, ditulis **"Tidak terbukti berguna setelah biaya 0,8%"**.
   - Bila salah satu dari (1) atau (2) gagal (atau $N < 30$), wajib ditulis **"Tidak terbukti"**.

---

## 4. Aturan Korelasi Komoditas ke Saham Sektornya

1. Pasangan komoditas & kelompok emiten yang diperiksa (hanya bila data Yahoo Finance mutakhir hingga $\ge$ Des 2026 dan minimal $N \ge 30$ hari beririsan dengan `idx_daily_summaries`):
   - **Emas (`GC=F`)** $\leftrightarrow$ rata-rata sama-rata (*equal-weight*) return harian emiten emas tercatat (`ANTM`, `MDKA`, `BRMS`, `ARCI`, `PSAB`, `EMAS`, `HRTA`).
   - **Minyak Mentah Brent (`BZ=F`)** & **WTI (`CL=F`)** $\leftrightarrow$ emiten migas (`MEDC`, `ELSA`, `ENRG`, `AKRA`, `RAJA`, `PGAS`).
   - **Tembaga (`HG=F`)** $\leftrightarrow$ emiten tembaga/mineral logam (`AMMN`, `MDKA`, `ANTM`, `TINS`, `INCO`).
   - **Batubara, Nikel murni, CPO**: tidak ada simbol futures harian gratis yang aktif/utuh di Yahoo Finance (`MTF=F` dan `NCF=F` gagal/kosong), sehingga dicatat jujur **"sumber harian tidak tersedia"** dan tidak ditampilkan angkanya.
2. Untuk setiap pasangan yang datanya lengkap, dihitung korelasi Pearson $r$ beserta jumlah hari $N$:
   - **Hari yang sama ($t$)**: $\text{corr}(R_{\text{komoditas}, t}, R_{\text{kelompok saham}, t})$.
   - **Lag 1 hari ($t-1 \to t$)**: $\text{corr}(R_{\text{komoditas}, t-1}, R_{\text{kelompok saham}, t})$ (mengingat komoditas AS/Eropa tutup malam WIB setelah IDX tutup).
3. Seluruh tampilan wajib memuat peringatan **"Korelasi, bukan sebab-akibat dan bukan sinyal beli/jual"**.

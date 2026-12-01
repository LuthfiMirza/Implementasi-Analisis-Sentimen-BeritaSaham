# Riset R5 — Ikuti Tren, Keluar Saat Tren Rusak, dan Aliran Dana Asing

> **Tanggal**: 1 Desember 2026
> **Plan**: `docs/research/R5_PLAN_trend_following_aliran_dana.md` (amandemen dikunci di commit `2d587a6`)
> **Kode**: `quant/research_r5/` · **Output**: `output/research_r5/`
> **Pelaksana**: dimulai sesi sebelah (Bagian A, kerangka B & C), dilanjutkan & diselesaikan sesi utama
> setelah sesi sebelah terputus.

---

## 1. Jawaban untuk 3 pertanyaan user

1. **Mengenali tren pasar:** bisa, dan cara paling sederhana sudah cukup. Aturan **"rata-rata 50 hari
   IHSG di atas rata-rata 200 hari"** (MA50 > MA200) terbukti di 25 tahun data: memotong kerugian
   terdalam **sekitar setengahnya** (−22% s/d −24% vs −41% s/d −61% kalau pegang terus), tapi
   **tidak menambah untung**. Filter ini **rem**, bukan mesin uang.
2. **Ikut tren saham, keluar saat tren rusak:** versi terbaik (beli saham paling kuat 6 bulan, keluar
   pakai trailing 3×ATR, hanya saat pasar tren naik) memang **jauh lebih jinak** daripada strategi
   sebelumnya: turun terdalam akun hanya −16% s/d −24%. Tapi di periode cek **kalah dari sekadar
   memegang IHSG** (2013–2020) dan **untungnya bergantung pada 1 trade** (2021–2026). Vonis:
   **TIDAK LAYAK** sebagai strategi uang riil, walau ini hasil paling "sehat" sejauh ini.
3. **Ikut aliran dana asing / "bandar":** data asing baru **94 hari** dan **bolong sebulan penuh**
   (22 Sep–30 Okt). Dari data yang ada, asing cenderung **membeli saham yang sudah naik**, dan tidak
   ada pola yang jelas untuk hari-hari setelahnya. Data broker ("bandar") **tidak ada** di proyek.
   Data KSEI yang tersimpan ternyata **data contoh**, bukan data asli.

---

## 2. Bagian A — Tren pasar (IHSG 2001–2026)

Strategi: pegang IHSG saat tren naik, kas saat tidak. Biaya 0,4% per perpindahan. Posisi dibuka di
close t+1 setelah sinyal di close t.

| Definisi | 2001–2012 CAGR / turun terdalam | 2013–2020 | 2021–2026 |
|---|---|---|---|
| **Beli-diamkan IHSG** | 22,5% / −60,7% | 4,2% / −41,1% | −2,2% / −46,3% |
| **MA50 > MA200 (terpilih)** | 20,4% / **−24,3%** | 3,1% / **−22,4%** | −0,4% / **−23,7%** |
| Close > MA200 | 20,2% / −28,6% | 0,3% / −28,5% | −2,2% / −25,2% |
| Momentum 6 bulan | 18,0% / −36,2% | 3,2% / −26,6% | −4,0% / −31,6% |
| Donchian 100/50 | 11,6% / −26,5% | 3,7% / −12,1% | 0,7% / −16,3% |
| 2 dari 3 | 19,5% / −29,4% | 2,2% / −25,8% | −2,8% / −28,5% |

- MA50>MA200 dipilih dari 2001–2012 (Calmar tertinggi 0,84), lalu **lulus ketiga gate** di kedua
  periode cek. Turun terdalam ≤70% dari beli-diamkan, Calmar ≥ beli-diamkan, dan CAGR ≥70% dari
  beli-diamkan.
- Di pasar sekitar 62–73% waktu, berpindah hanya **~1 kali per tahun**.
- Total return: 2001–2012 +762% (vs +952%), 2013–2020 +26% (vs +38%), 2021–2026 −2,3% (vs −11,6%).

**Pelajaran:** pasar Indonesia bisa turun 40–60% dari puncak. Filter tren yang lambat menghindari
sebagian besar penurunan besar, dengan harga sedikit ketinggalan saat pasar pulih.

---

## 3. Bagian B — Tren saham, keluar saat tren rusak (akun Rp18 jt, 4 slot, biaya 0,8%)

### 3.1 Pemilihan di 2004–2012 (58 saham histori panjang, filter MA50>MA200)

| Masuk + Keluar | Rp18 jt jadi | CAGR | Turun terdalam | Calmar | PF | Trade | Lama pegang |
|---|---:|---:|---:|---:|---:|---:|---:|
| **E3 (kuat 6 bln) + X2 (trailing 3×ATR)** ← terpilih | Rp60,3 jt | 14,6% | **−15,8%** | **0,93** | 2,53 | 65 | 51 hari |
| E3 + X3 (terendah 20 hari) | Rp59,9 jt | 14,5% | −17,0% | 0,85 | 2,63 | 69 | 47 hari |
| E1 (breakout 55) + X1 (MA50) | Rp106,3 jt | 22,2% | −30,1% | 0,74 | 1,93 | 153 | 60 hari |
| E1 + X2 | Rp106,7 jt | 22,2% | −38,4% | 0,58 | 1,74 | 175 | 52 hari |
| E3 + X1 | Rp50,9 jt | 12,4% | −21,9% | 0,57 | 2,35 | 68 | 49 hari |
| E2 (tren tersusun) + X1 | Rp97,5 jt | 21,0% | −37,6% | 0,56 | 1,59 | 231 | 31 hari |
| E1 + X3 | Rp100,5 jt | 21,4% | −41,3% | 0,52 | 1,58 | 194 | 47 hari |
| E2 + X3 | Rp53,4 jt | 13,0% | −37,9% | 0,35 | 1,47 | 183 | 41 hari |
| E2 + X2 | Rp30,0 jt | 5,9% | −48,1% | 0,12 | 1,16 | 186 | 41 hari |

Semua 9 kombinasi untung di 2004–2012, tapi **tidak ada yang mengalahkan IHSG** (+513% di periode
yang sama). Bahkan di periode penemuan, memegang IHSG lebih menguntungkan.

### 3.2 Kombinasi terpilih (E3 + X2) di periode cek

| | 2004–2012 (penemuan) | **2013–2020 (cek 1)** | **2021–2026 (cek 2)** |
|---|---:|---:|---:|
| Rp18 jt jadi | Rp60,3 jt | **Rp21,4 jt** (+18,7%) | **Rp20,8 jt** (+15,3%) |
| IHSG di periode sama | +512,7% | +37,6% | −11,3% |
| CAGR | 14,6% | 2,2% | 2,9% |
| Turun terdalam akun | −15,8% | −22,0% | −24,2% |
| Profit factor | 2,53 | 1,35 | 1,45 |
| Trade / win rate | 65 / 55% | 41 / 34% | 24 / 38% |
| Rata-rata per trade vs masuk acak | +8,7% vs +3,9% | +2,1% vs 0,0% | +3,3% vs +2,5% |
| Tanpa 5 trade terbaik | +Rp5,3 jt | **−Rp6,2 jt** | **−Rp5,2 jt** |

| Gate (B.6) | 2013–2020 | 2021–2026 |
|---|---|---|
| H1 PF ≥ 1,5 & untung | ❌ (1,35) | ❌ (1,45) |
| H2 > IHSG & > rata-rata universe | ❌ (kalah IHSG) | ❌ (menang IHSG, kalah universe*) |
| H3 > masuk acak, CI95 > 0 | ❌ | ❌ |
| H4 untung tanpa 5 trade terbaik | ❌ | ❌ (1 trade = +Rp6,3 jt dari total +Rp2,8 jt) |
| H5 turun terdalam ≤ 35% | ✅ | ✅ |
| **Vonis** | **TIDAK LAYAK** | **TIDAK LAYAK** |

\* Rata-rata return universe 2021–2026 (+421%) didominasi beberapa saham yang naik puluhan kali
lipat, jadi pembanding ini berat. Tapi vonis tetap sama karena H1, H3, dan H4 juga gagal.

**Sensitivitas** (2013–2020 / 2021–2026, return akun):
- slot tetap Rp4,5 jt: +22% / +20%,
- tanpa keluar saat pasar padam: +17% / +11%,
- biaya 0,4%: +24% / +18%,
- biaya 1,2%: +14% / +13%.

Semua kecil-positif. Tidak ada varian yang mengubah vonis.

**Bacaan jujurnya:**
- Gaya "ikut tren, keluar saat tren rusak" **lebih sehat** dari strategi sebelumnya. Kerugiannya
  terkendali (stop bencana hanya kena 2 kali per periode), dan rata-rata per trade positif.
- Tapi **hasil bersihnya kecil** (2–3% per tahun) dan **bergantung pada segelintir trade besar**.
  Itu wajar untuk trend following (banyak kalah kecil, sedikit menang besar), tapi di data cek
  jumlah menang besarnya terlalu sedikit untuk dipercaya.
- Setelah dikurangi kerugian ke 18 jt-an, hasilnya **tidak lebih baik dari menabung atau memegang
  indeks** di 2013–2020.

---

## 4. Bagian C — Aliran dana asing (EKSPLORATIF, bukan aturan)

Data `idx_daily_summaries` (scrape BEI): 94 hari bursa (29 Mei–27 Nov 2026), 88 saham likuid
(rata-rata transaksi 20 hari sebelumnya ≥ Rp30 miliar), 4.315 observasi. Return dihitung dari
close t+1 (data asing hari t baru terbit setelah bursa tutup).

| Kuintil beli bersih asing 5 hari | Median net asing | Return 5 hari SEBELUM | 5 hari SESUDAH | 20 hari SESUDAH |
|---|---:|---:|---:|---:|
| 1 (asing jual paling banyak) | −Rp101 M | −0,82% | +1,26% | +1,07% |
| 2 | −Rp23 M | −0,70% | +1,10% | −0,81% |
| 3 | −Rp3 M | −0,41% | +1,14% | −2,16% |
| 4 | +Rp6 M | +1,18% | +1,84% | +0,19% |
| 5 (asing beli paling banyak) | +Rp55 M | **+2,95%** | +1,67% | +0,71% |

- Saham yang paling banyak dibeli asing **sudah naik +2,95% di 5 hari sebelumnya**. Asing cenderung
  **ikut harga**, bukan mendahului harga.
- Sesudahnya tidak ada pola yang searah. Kuintil "asing jual terbanyak" malah sedikit lebih baik di
  20 hari. Dengan 94 hari data yang tumpang-tindih, semua selisih ini masih dalam batas kebetulan.
- "Beli bersih asing ≥5 hari beruntun" (129 observasi): 5 hari sesudahnya +1,42%, 20 hari +0,12%.
  Tidak menonjol.

**Hipotesis forward yang dikunci** (diuji mulai 1 Des 2026, BELUM aturan):
> Di antara sinyal masuk tren Bagian B (dengan filter pasar), trade yang pada hari sinyal punya beli
> bersih asing 5 hari > 0 dibandingkan dengan yang ≤ 0. Dinilai setelah minimal 40 trade per
> kelompok. Didukung bila kelompok asing-beli unggul ≥ 1 pp per trade (net 0,8%) dengan CI95 bawah > 0.

### 4.1 Kelengkapan data (perlu perhatian)

- **33 hari bursa bolong** di data asing: 4 Sep, 15–17 Sep, **22 Sep – 30 Okt (hampir semua hari)**,
  dan 26 Nov. Penyebab utama (sesuai `plan.md` Fase FG-1 & commit `3d5fb8e`, 25 Nov): sinkronisasi
  Yahoo (`yahoo_live_sync`, mulai 22 Sep) mengisi tabel yang sama dengan `foreign_net = 0`, sehingga
  scraper BEI mengira hari itu sudah ada dan **melewatinya**. Setelah perbaikan 25 Nov, backfill hanya
  mencakup 17–25 Nov. **Saran:** backfill 4 Sep – 30 Okt dan 26 Nov dengan
  `php artisan idx:fetch-daily-summary --date=...` (atau `--file=`) sebelum riset aliran asing berikutnya.
  Tidak dijalankan di R5 (riset read-only).
- **KSEI:** isi tabel `ksei_ownerships` = 24 baris, 2 snapshot (Jun & Jul 2026), source
  **`ksei_sample`** (data contoh/sintetis). Command `ksei:fetch-ownership` **wajib `--file=`** (tidak
  ada endpoint otomatis), jadi jadwal bulanan di `routes/console.php` tidak pernah mengisi data asli.
  **Data KSEI asli = nol.**
- **Broker summary ("bandar"):** tidak ada. Pilihan: ekspor manual dari platform yang syarat
  layanannya mengizinkan, atau vendor berbayar. Jangan scraping platform yang melarangnya.

---

## 5. Perbaikan implementasi selama eksekusi (transparansi)

Aturan yang dikunci di amandemen **tidak diubah**. Yang diperbaiki adalah bug kode. Perbaikan di
Bagian B dilakukan **sebelum hasil B pernah keluar**, karena versi awal crash sebelum menghasilkan
angka.

| Bagian | Bug di versi sesi sebelah | Perbaikan |
|---|---|---|
| A | Gate membandingkan dengan **strategi MA200**, bukan **beli-diamkan IHSG** → vonis "gagal" salah | Pembanding beli-diamkan dihitung benar → MA50>MA200 **lulus** |
| A | Posisi `shift(1)` = eksekusi di close yang sama dengan sinyal (lookahead kecil) | `shift(2)` = sinyal close t, beli close t+1 |
| B | Nama definisi dipakai sebagai nama kolom → crash `KeyError: 'MA200'` | Peta nama → kolom |
| B | Pemilihan kombinasi memakai return, bukan Calmar (B.4) | Calmar akun |
| B | Rumus CAGR salah urutan operasi | Diperbaiki |
| B | U-WIDE memakai harga mentah tanpa `price_adjustments.json` | Loader R1-B (sudah terkoreksi) |
| B | E3 diulang per ticker (sinyal ganda, sangat lambat) | Sekali per akhir bulan |
| B | CI95 vs acak hanya varians acak | Varians kedua kelompok |
| B | Data 58 saham punya 26 lonjakan palsu (mis. MAPI 2018 −90%/+891%, HMSP 2007 −93%/+1.445%, AKRA 2007 +400%/−78%) | 17 bar lonjakan-balik dibuang, 9 lompatan permanen ≥50% disesuaikan (daftar: `part_b_data_cleaning.csv`) |
| C | Likuiditas pakai nilai hari itu; return dari close t; harga mentah | Likuiditas 20 hari sebelumnya; return dari close t+1; harga terkoreksi |

Catatan: sesi sebelah sempat melihat hasil Bagian A versi bug (pembanding salah). Perbaikan pembanding
tidak mengubah **pemilihan** (tetap Calmar tertinggi di 2001–2012 = MA50>MA200), hanya penilaian gate.

---

## 6. Keterbatasan

- **Survivorship:** 58 saham histori panjang adalah saham besar yang masih ada di 2026. Hasil
  2004–2020 cenderung terlalu bagus. Periode 2021–2026 (130 saham) ikut gagal, jadi vonis tidak
  bergantung pada bias ini.
- Bar harian: eksekusi di close, ARA/ARB dan antrean tidak dimodelkan.
- Pembersihan data otomatis (ambang 35%/50%) bisa membuang gerakan asli yang sangat jarang.
- Bagian C: 94 hari, bolong sebulan, observasi tumpang-tindih. Murni deskriptif.

---

## 7. Kesimpulan & langkah berikutnya

| Temuan | Status |
|---|---|
| Filter tren pasar MA50>MA200 | ✅ **Terbukti** mengurangi kerugian terdalam ~setengah, 25 tahun, 3 periode |
| Trend following saham (E3+X2) | ⚠️ Lebih sehat dari strategi lain, tapi **TIDAK LAYAK** (untung kecil, bergantung 1–5 trade, kalah IHSG 2013–2020) |
| Aliran asing | ❓ Belum bisa disimpulkan (data pendek & bolong); asing cenderung ikut harga |
| "Bandar" / broker | ❌ Tidak ada data |

Saran:
1. **Challenge Rp18 jt tetap ditunda.** Tapi kalau suatu saat jalan, **filter MA50>MA200 IHSG layak
   dipakai sebagai rem**: tidak membuka posisi baru saat filter padam.
2. **Paper forward test E3+X2 + filter pasar** mulai Des 2026 boleh dijalankan sebagai pengumpul data,
   karena aturannya sederhana dan risikonya terkendali. Ini **bukan** bukti bahwa strategi akan untung.
3. **Perbaiki pengumpulan data**: backfill aliran asing Sep–Okt, dan putuskan apakah KSEI mau diisi
   manual tiap bulan. Tanpa data yang lengkap, riset "aliran dana" tidak bisa maju.

Ini bukan saran investasi personal. Semua hasil adalah data historis.

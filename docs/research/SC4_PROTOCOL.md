# SC4 — Radar ARA: aturan studi (dikunci 8 Des 2026, sebelum hasil dilihat)

Yang sudah dilihat sebelum dokumen ini ditulis hanya **hari yang sama**: apakah rumus batas ARA cocok
dengan harga tertinggi harian. Return atau ARA **hari berikutnya** belum dihitung sama sekali.

## Batas ARA

| Harga acuan (`previous`) | Batas naik |
|---|---|
| Rp11 – 200 | 35% |
| > Rp200 – 5.000 | 25% |
| > Rp5.000 | 20% |

Harga ARA = `previous × (1 + batas)`, dibulatkan **ke bawah** ke fraksi harga
(< Rp200: 1; Rp200–<500: 2; Rp500–<2.000: 5; Rp2.000–<5.000: 10; ≥ Rp5.000: 25).

Cek terhadap `idx_daily_summaries` (29 Mei – 7 Des 2026): untuk papan 1, 2, 5 tidak ada satu pun
harga tertinggi yang melewati harga ARA hitungan.

Papan dibaca dari karakter ke-5 kolom `remarks`. Penafsirannya **disimpulkan dari data**, bukan dari
dokumen resmi: `1`, `2`, `5` mengikuti tabel di atas; `3` (diduga Akselerasi) dan `4` (diduga
Pemantauan Khusus) tidak pernah naik lebih dari 10% sehingga **dikeluarkan**.

## Semesta (per hari D)

Sumber `idx_daily_summaries`, bukan `yahoo_live_sync`. Papan 1/2/5, `previous` > 10, `volume` > 0,
nilai transaksi hari D ≥ Rp1 miliar.

## Kategori radar (boleh tumpang tindih)

1. `ara` — tutup tepat di harga ARA.
2. `dekat_ara` — tidak tutup di ARA, tetapi kenaikan tutup ≥ 70% dari batas.
3. `beruntun` — tutup di ARA pada D **dan** hari bursa sebelumnya.
4. `volume` — volume D ≥ 3 × rata-rata volume 20 hari bursa sebelumnya (D tidak ikut). Butuh 20 hari
   sebelumnya tersedia untuk saham itu dan rata-rata > 0.

Semua dihitung hanya dari data sampai D.

## Ukuran

Hari masuk = hari bursa pasar berikutnya setelah D (D+1).

1. Utama: porsi kejadian yang **tutup di ARA** pada D+1.
2. Tambahan: porsi yang **menyentuh ARA** (high = harga ARA) pada D+1.
3. Pembanding: porsi yang sama untuk **semua saham dalam semesta** pada tanggal yang sama
   (selisih dihitung per tanggal, dibobot jumlah kejadian). Saham tanpa transaksi di D+1 = tidak ARA.
4. Bisakah dibeli: porsi kejadian yang pada D+1 `open` = `low` = harga ARA (terkunci).
5. Hasil bila dibeli di `open` D+1, dijual di `close` D+1 dan D+5, return berantai close/previous,
   dikurangi biaya 0,8%. Kejadian terkunci tidak ikut. `open` 0 padahal ada transaksi: diisi memakai
   rasio open/close Yahoo (cara yang sama dengan rapor SC2); bila tidak bisa, dibuang. Dibandingkan
   dengan rata-rata semesta pada tanggal yang sama. Saham tanpa data sampai horizon: dibuang dan
   jumlahnya dilaporkan.

Hari pasar yang datanya bolong untuk satu saham tidak dilompati: kejadian itu dibuang dari ukuran return.

## Ketidakpastian dan keputusan

- Interval keyakinan: bootstrap per tanggal, 2.000 ulangan, seed 20261208.
- 4 kategori diuji → koreksi Bonferroni (interval 98,75%).
- Periode dibagi dua menurut tanggal kejadian.
- "**Lebih sering ARA besok**" hanya bila batas bawah selisih porsi > 0 **dan** selisih positif di kedua
  separuh, dan minimal 30 kejadian.
- "**Berguna untuk trading**" hanya bila batas bawah selisih return bersih > 0, rata-rata return bersih
  > 0, dan positif di kedua separuh. Selain itu "tidak terbukti".

## Cara menampilkan

- Angka ditulis sebagai **frekuensi masa lalu** (M dari N kejadian) berdampingan dengan tingkat dasar,
  per kategori. Tidak ditempelkan sebagai peluang pada saham tertentu.
- Daftar radar bukan saran beli.
- Pick `ara`, `dekat_ara`, `volume` dicatat ke rapor SC2 (sumber `radar_ara`, `radar_dekat_ara`,
  `radar_volume`; dipisah saat implementasi agar volume yang jumlahnya jauh lebih banyak tidak
  menenggelamkan yang lain; aturan studi tidak berubah) **hanya untuk hari data
  terbaru**; riwayat tidak diisi surut. Itu uji majunya.

Perubahan aturan setelah hasil dilihat harus ditulis di sini beserta hasil versi lama.

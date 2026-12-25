# Riset berita & keadaan data, 25 Des 2026

## 1. Data
- Bursa libur 24 dan 25 Des (cuti bersama + Natal): tidak ada harga untuk diisi. Buka lagi 28–30 Des.
- Berita 16–23 Des: 165–274 artikel/hari (8–15 Des: 53–179). Arsip intraday 15m/5m lengkap 131 kode s.d. 23 Des; 1m 120–131.
- Bolong: ringkasan IDX 16–18 Des hanya 50–75 saham, harga harian 17–18 Des hanya 130 saham. Butuh file IDX yang
  disimpan lewat browser (Cloudflare tidak ditembus).

## 2. Temuan: berita salah tautan
Kode saham yang juga kata biasa cocok dengan huruf kecil. Dari 12.502 artikel, sekitar 2.794 (22%) tertaut salah:
PADA 1.258/1.269, EMAS 523/556, KOTA 178/215, RAJA 112/165, CUAN 106/172. Pencocokan diperbaiki untuk berita baru.
Baris lama BELUM diubah. Akibatnya skor sentimen/DSS saham-saham itu dari data lama tidak bisa dipercaya.

## 3. Uji NA1 (protokol: docs/research/NEWS_ATTENTION_PROTOCOL.md)
9.035 artikel dipakai, 2.708 salah tautan dibuang. Entry open D+1, keluar close D+5, biaya 0,8%, split 30 Okt 2026.

| Hipotesis | Paruh | n | net/trade | selisih vs pasar | t | menang |
|---|---|---|---|---|---|---|
| Lonjakan berita | latih | 186 | -3,10% | -0,64% | -1,77 | 35% |
| Lonjakan berita | uji | 133 | -1,11% | +0,03% | 0,77 | 38% |
| Mayoritas positif | latih | 106 | -1,42% | -0,40% | -0,43 | 36% |
| Mayoritas positif | uji | 61 | +0,18% | +1,38% | 1,46 | 48% |
| Mayoritas negatif | latih | 39 | -3,23% | -0,98% | -1,48 | 23% |
| Mayoritas negatif | uji | 31 | -0,67% | +1,13% | 1,23 | 45% |

**Ketiganya TIDAK LULUS.** Positif di paruh uji tidak didukung paruh latih dan t jauh di bawah 2,4.
(t dihitung dari rata-rata per tanggal, jadi tandanya bisa beda dari rata-rata per trade.)

## 4. Uji maju (s.d. 23 Des, sampel masih sangat kecil)
| Uji | Selesai | Net rata-rata | Menang |
|---|---|---|---|
| RB1 reversal | 40 (4 hari) | +0,51% | 14/40 |
| RB2 gap turun | 12 (3 hari) | -0,23% | 4/12 |
| RB3 turun + berita positif | 0 | - | - |
| Pola A/B | 0 (25 sinyal/posisi) | - | - |
| Pola + stop 8% | 1 | -9,82% | 0/1 |
| Keranjang R6/R6A | kas (filter IHSG mati) | 0% | - |

Belum ada yang bisa disimpulkan.

## 5. Lain-lain
`NewsEventRadarIntegrationTest` gagal (juga tanpa perubahan hari ini), diduga tanggal data tes sudah terlalu lama.

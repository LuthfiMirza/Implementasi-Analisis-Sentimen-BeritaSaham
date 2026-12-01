# R6 — Keranjang 10 Saham Terkuat + Filter Tren IHSG (ATURAN TERKUNCI)

> **Ditulis & dikunci**: 1 Desember 2026, SEBELUM simulasi dijalankan. Commit file ini lebih dulu
> dari commit hasil.
> **Latar**: R5 menemukan filter MA50>MA200 IHSG lolos uji sebagai rem, sedangkan strategi 4 saham
> (E3+X2) gagal karena untungnya bergantung pada 1–5 trade. R6 menguji versi yang lebih
> terdiversifikasi dan jarang transaksi (rebalance bulanan), sesuai permintaan user: "hold beberapa
> hari/lebih, tidak keluar-masuk tiap hari".

## Aturan utama (S-MAIN)

- **Universe & data**: sama dengan R5 Bagian B (`quant/research_r5/trend_stocks.py::load_universe`):
  U-LONG 58 saham (data dibersihkan seperti R5) untuk 2004–2020; U-WIDE 130 saham
  (`price_adjustments.json`) untuk 2021–2026.
- **Kelayakan saham (dicek di close hari rebalance)**: rata-rata nilai transaksi 20 hari sebelumnya ≥
  Rp10 miliar (U-LONG) / ≥ Rp30 miliar (U-WIDE); `close > SMA200`; return 126 hari tersedia.
- **Pemilihan**: setiap **hari bursa terakhir tiap bulan**, ambil **10 saham** dengan return 126 hari
  tertinggi di antara yang layak (seri sama → kode alfabetis). Bobot sama (1/10). Kalau yang layak
  < 10, sisa bobot = kas.
- **Filter pasar**: IHSG `SMA50 > SMA200` (definisi R5 A, sinyal close t).
  - Saat rebalance, kalau filter mati → seluruh portofolio kas sampai rebalance berikutnya.
  - Di tengah bulan, kalau filter mati di close t → jual semua di close t+1, tetap kas sampai
    akhir bulan berikutnya ketika filter hidup lagi.
- **Eksekusi**: di **close hari bursa berikutnya** setelah hari keputusan. Hanya saham yang berubah
  yang ditransaksikan; saham yang tetap terpilih dibiarkan (bobot tidak dikembalikan ke 1/10 kecuali
  karena penjualan/pembelian).
- **Biaya**: 0,4% per sisi (0,8% bolak-balik) atas nilai yang ditransaksikan. Kas berbunga 0%.
- **Modal**: Rp18.000.000, tanpa pembulatan lot (catatan keterbatasan).

## Varian (dilaporkan, TIDAK dipakai memilih)

- V-N8: 8 saham. V-N15: 15 saham.
- V-NOFILTER: tanpa filter pasar.
- V-FEE: biaya 0,2% & 0,6% per sisi.
- Ekuitas dicatat juga untuk **IHSG beli-diamkan** dan **IHSG + filter** (R5 A).

## Periode

- P1 2004-01-01 → 2012-12-31 (U-LONG), P2 2013-01-01 → 2020-12-31 (U-LONG),
  P3 2021-09-02 → 2026-11-30 (U-WIDE). Tiap periode mulai dari Rp18 jt.
- Tidak ada parameter yang dipilih dari data. Semua periode dinilai sama; **P2 & P3 adalah bukti utama**.

## Kontrol acak

Untuk tiap periode: 200 simulasi yang identik dengan S-MAIN, tapi 10 saham diambil **acak** dari
saham yang layak (seed 20261201 + nomor simulasi). Dilaporkan: persentil CAGR S-MAIN di antara
200 simulasi acak.

## Gate (S-MAIN, dinilai di P2 DAN P3)

- **G1** CAGR S-MAIN > CAGR IHSG beli-diamkan.
- **G2** Calmar S-MAIN > Calmar IHSG beli-diamkan.
- **G3** Max drawdown ≥ −35%.
- **G4** CAGR S-MAIN ≥ persentil ke-75 kontrol acak (pemilihan momentum memberi nilai tambah).
- **G5** Tetap untung setelah membuang kontribusi **3 saham penyumbang profit terbesar**.

Vonis: **LAYAK DIPAPER-TEST** (G1–G5 lulus di P2 & P3) / **LEMAH** (G3 lulus + minimal 3 dari 5 di
kedua periode) / **TIDAK LAYAK**.

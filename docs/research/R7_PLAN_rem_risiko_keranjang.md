# R7 — Rem Risiko untuk Keranjang Momentum R6 (ATURAN TERKUNCI)

> **Ditulis & dikunci**: 1 Desember 2026, SEBELUM simulasi dijalankan.
> **Dasar**: R6 (`docs/research/R6_PLAN_keranjang_momentum_filter_tren.md`, laporan
> `reports/research_r6_keranjang_momentum_20261201.md`). Semua aturan R6 berlaku kecuali yang diubah
> di bawah.

## Peringatan jujur (wajib di laporan)

Varian di sini dirancang **setelah melihat** di mana R6 jatuh (2013–2015 dan Jan–Mar 2026). Jadi
P2 dan P3 **bukan lagi data yang benar-benar baru** untuk R7. Untuk mengurangi bias:
- jumlah varian dibatasi 4 dan semuanya berupa aturan risiko yang umum (bukan disetel ke tanggal
  tertentu);
- varian **dipilih hanya dari P1 (2004–2012)**;
- vonis paling tinggi yang boleh diberikan adalah **"KANDIDAT PAPER-TEST"**. Bukti sesungguhnya
  hanya dari forward test mulai Des 2026.

## Varian (dikunci)

- **R7-0 (BASE)** = R6 S-MAIN apa adanya (harus mereproduksi angka R6).
- **R7-A Rem cepat**: tingkat eksposur dari IHSG di close t, dieksekusi di close t+1:
  - MA50 ≤ MA200 → 0% (sama dengan R6);
  - MA50 > MA200 dan close IHSG < MA50 → **50%** (semua posisi diperkecil setengah);
  - MA50 > MA200 dan close IHSG ≥ MA50 → 100%.
  Perpindahan 50% ↔ 100% boleh terjadi hari apa pun. Masuk dari 0% hanya di rebalance akhir bulan
  (sama dengan R6).
- **R7-C Bobot sesuai volatilitas**: bobot saham ∝ 1 / volatilitas harian 60 hari, dinormalkan supaya
  total bobot = (jumlah saham terpilih / 10), maksimal 20% per saham (kelebihan jadi kas).
- **R7-D Stop tren per saham**: kalau close sebuah saham < SMA50-nya, jual saham itu di close t+1;
  porsinya jadi kas sampai rebalance berikutnya.
- **R7-ALL** = A + C + D.

Batas per sektor/grup **tidak diuji**: kolom `stocks.sector` kosong di 105 dari 132 saham, dan
58 saham U-LONG tidak punya data sektor.

## Pemilihan & penilaian

- Pilih satu varian (A/C/D/ALL) dengan **Calmar tertinggi di P1 2004–2012**.
- Nilai varian terpilih di P2 (2013–2020) & P3 (2021–2026) dengan gate R6 G1–G5, ditambah
  **G6: turun terdalam lebih kecil dari R7-0 (BASE) di periode yang sama**.
- Kontrol acak: 200 keranjang acak dengan aturan varian terpilih yang sama (seed 20261201+i).
- Vonis: **KANDIDAT PAPER-TEST** (G1–G6 lulus di P2 & P3) / **LEMAH** (G3 & G6 lulus + ≥3 lainnya di
  kedua periode) / **TIDAK LAYAK**.

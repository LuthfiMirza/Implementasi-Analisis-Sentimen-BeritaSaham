# HG1 — Grid backtest 1 jam (aturan dikunci 2026-12-08, sebelum hasil dilihat)

Data: Yahoo 60m, 20 saham (BBCA BBRI BMRI BBNI TLKM ASII ANTM MDKA INCO PTBA ADRO ITMG BUMI DEWA BRPT GOTO AMMN UNTR MEDC PGAS),
diunduh 2026-12-08, dibekukan di data/*.csv. Rentang 2023-11-13 s.d. 2026-12-07.

Periode A (pencarian): 2023-11-13 .. 2025-05-31
Periode B (uji, tidak dilihat saat memilih): 2025-06-01 .. 2026-12-07

Grid (360 kombinasi, satu aturan berlaku untuk semua 20 saham):
- Arah: long, short
- Pemicu (dihitung di close bar i, masuk di OPEN bar i+1):
  E0 setiap bar | E1 close > high bar sebelumnya | E2 close <= 98% close hari sebelumnya |
  E3 volume > 2x rata-rata 20 bar sebelumnya | E4 close < low bar sebelumnya
- Target: 1, 2, 3, 5 %  | Batas rugi: 1, 2, 3 %
- Pegang maks: EOD (close bar terakhir hari masuk), 1D (close hari bursa berikutnya), 3D
- TP & SL kena di bar yang sama -> dianggap SL (konservatif). Gap melewati level -> isi di open.
- Bar masuk tidak boleh bar terakhir hari itu (closing auction).
- Satu posisi per saham per kombinasi (tidak tumpang tindih).
- Biaya 0,8% pulang-pergi.
- Jendela yang memuat lompatan bar >40% (aksi korporasi) dibuang.

Pemilihan di A: n >= 200 trade, urut menurut t-stat rata-rata net per TANGGAL; ambil 10 teratas.
Lolos di B bila SEMUA: rata net > 0, PF >= 1,1, t-stat per tanggal >= 2,0,
dan rata net > persentil 95 dari 1000 sampel masuk acak (arah/TP/SL/pegang sama, jumlah trade sama).
Short hanya informasi: short ritel di BEI sangat terbatas.
Hasil gagal = hasil sah. Tidak ada setelan ulang setelah melihat B.

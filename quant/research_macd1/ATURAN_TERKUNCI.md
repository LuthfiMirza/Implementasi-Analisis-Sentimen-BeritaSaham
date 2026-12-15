# MACD1 — Uji SUPER MACD IDX (mode Swing, harian) — ATURAN TERKUNCI

> **Ditulis & dikunci**: 15 Des 2026, SEBELUM sinyal pertama dihitung dan sebelum hasil apa pun dilihat. Commit file ini
> lebih dulu dari commit skrip dan hasil.
> **Latar**: indikator TradingView "SUPER MACD — IDX" (algotradewise.my.id, `superMACD.pine`, Pine v5) menampilkan tanda
> BUY/EXIT tanpa hasil uji. Pertanyaan: apakah mengikuti tanda itu untung setelah biaya, dan apakah filter-nya menambah
> nilai dibanding masuk acak? Aturan uji mengikuti R5/R6 (biaya 0,8%, pembanding acak, gate, tiga periode).

## 1. Aturan sinyal (salinan setia kode Pine, preset Swing, harian)

Semua dihitung di close hari t dari data hari t dan sebelumnya:

- MACD(12, 26, 9) dari close, EMA dengan `ewm(adjust=False)`. `bullCross` = MACD naik memotong garis sinyal; `bearCross` = turun.
- **HTF**: MACD mingguan (candle Senin–Jumat, close terakhir pekan itu) dengan MACD(12,26,9); hari t memakai candle mingguan
  **sebelumnya yang sudah selesai** (padanan `m[1]` + `lookahead_on`). `htfBull` = MACD mingguan > sinyal mingguan.
- `trendOK` = close > EMA50 dan EMA50 > EMA200.
- `rsiOK` = RSI14 (Wilder/RMA) antara 50 dan 70 (inklusif).
- `volumeOK` = volume hari t ≥ 1,2 × SMA20 volume **bar sebelumnya** (tanpa hari t).
- `liquidityOK` = rata-rata 20 hari (tanpa hari t) dari close × volume ≥ Rp5 miliar.
- **BUY** = `bullCross` DAN htfBull DAN trendOK DAN rsiOK DAN volumeOK DAN liquidityOK.
- **EXIT** = `bearCross` (tanpa syarat lain).
- Mode Day Trade (bar 60 menit) TIDAK diuji: tidak ada data intraday panjang. Divergence tidak diuji (tidak ada aturan masuk/keluar).

## 2. Eksekusi (sama dengan R5/R6)

- Masuk di **close hari bursa berikutnya** setelah BUY (t+1). Keluar di **close hari bursa berikutnya** setelah EXIT
  pertama sesudah masuk. Satu posisi per saham; BUY saat masih memegang diabaikan.
- Biaya **0,4% per sisi** (0,8% bolak-balik). Tanpa stop, tanpa target, tanpa batas lama tahan (aturan indikator sendiri).
  Posisi yang belum keluar di akhir periode dinilai di close terakhir periode.
- Hasil per trade = close keluar / close masuk − 1 − 0,8%.

## 3. Data dan periode

- Loader & pembersihan data **sama dengan R5 Bagian B** (`quant/research_r5/trend_stocks.py::load_universe`): U-LONG (55 saham
  terbaca) untuk P1 dan P2, U-WIDE (111 saham, harga terkoreksi) untuk P3.
- **P1** 2004-01-01 → 2012-12-31 (long), **P2** 2013-01-01 → 2020-12-31 (long), **P3** 2021-09-02 → 2026-11-30 (wide).
  Sinyal dihitung dengan riwayat sebelum periode (pemanasan indikator), tetapi masuk hanya jika t di dalam periode.
- Tidak ada parameter yang dipilih dari data. **P2 dan P3 adalah bukti utama**; P1 dilaporkan.

## 4. Kontrol acak (tidak dipakai memilih apa pun)

- **KA** (dipakai gate G3): untuk tiap trade sinyal, ambil satu hari acak pada saham yang sama di periode yang sama di antara
  hari dengan `liquidityOK`; masuk di close hari itu +1, keluar dengan aturan EXIT yang sama. 200 simulasi, seed 20261215.
- **KB** (hanya dilaporkan): sama, tetapi hari acak harus `liquidityOK` DAN `trendOK`.
- Dilaporkan: persentil rata-rata net per trade sinyal di antara 200 simulasi.

## 5. Varian (dilaporkan, TIDAK dipakai memilih)

- **V-RAW**: tanpa filter (hanya `bullCross`), untuk melihat apakah filter menambah nilai.
- **V-STOP15**: aturan utama + keluar bila close ≤ 85% harga masuk.
- **V-HOLD20**: aturan utama BUY, keluar tetap 20 hari bursa sesudah masuk.
- **V-FEE**: biaya 0,2% dan 0,6% per sisi.

## 6. Ukuran

Tiap periode: jumlah trade, rata-rata dan median net per trade, win rate, profit factor (PF), rata-rata hari tahan, rata-rata
net setelah membuang 3 trade terbaik, selang 95% rata-rata (bootstrap per bulan masuk, 2000 ulangan, seed 20261215),
jumlah saham berbeda, dan 5 trade terbaik sebagai bagian dari total untung.

## 7. Gate (aturan utama, dinilai di P2 DAN P3)

- **G1** rata-rata net per trade > 0.
- **G2** PF ≥ 1,3.
- **G3** rata-rata net ≥ persentil ke-75 kontrol KA (filter MACD memberi nilai tambah dibanding masuk acak).
- **G4** rata-rata net tetap > 0 setelah membuang 3 trade terbaik.
- **G5** jumlah trade ≥ 100 (kurang dari itu: vonis "DATA TIDAK CUKUP" untuk periode itu).

**Vonis**: **LAYAK DIPAPER-TEST** (G1–G5 lulus di P2 dan P3) / **LEMAH** (G1 dan G4 lulus di P2 dan P3 plus minimal 3 dari 5 gate
di keduanya) / **TIDAK LAYAK** (selain itu). Uji maju tanpa uang tetap wajib sebelum uang asli, apa pun vonisnya.

## 8. Batasan yang diakui sebelum uji

- Replikasi saya atas kode Pine, bukan eksekusi di TradingView. Selisih kecil (seed EMA, data penyedia) mungkin ada.
- Harian saja; sinyal Day Trade 60 menit tidak teruji. Modal, lot, dan bursa tidak disimulasi; ini uji per trade.
- Banyak sinyal muncul pada hari yang sama (pasar naik bersamaan), jadi trade tidak sepenuhnya independen; selang bootstrap
  per bulan dipakai untuk memperhitungkannya sebagian.

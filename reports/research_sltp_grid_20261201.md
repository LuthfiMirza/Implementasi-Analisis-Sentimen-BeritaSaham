# Riset Pola Stop Loss & Target Profit (Grid SL 1–4%, TP 2–5%, Pegang 1–10 Hari)

> **Tanggal**: 1 Desember 2026
> **Kode**: `quant/research_sltp/run_sltp.py` · **Output**: `output/research_sltp/{main,optimis_fee08,optimis_fee04,konservatif_tanpa_biaya,optimis_tanpa_biaya}/`
> **Pertanyaan user**: "Coba test banyak pola, SL 1/2/3%, target ~3% yang penting konsisten."
> **Pilihan user (1 Des)**: saham likuid; bandingkan beberapa aturan masuk; pilih di 2021–2023
> lalu cek di 2024+; grid SL 1–4% × target 2–5% × pegang 1/3/5/10 hari.

---

## 1. Jawaban singkat

**Tidak ada kombinasi stop loss / target / lama pegang yang konsisten untung.** Dari 192
kombinasi (64 kombinasi × 3 aturan masuk), **tidak satu pun** yang rata-ratanya positif di periode
mana pun, dengan biaya riil 0,8%.

**Target 3%** juga tidak menolong. Win rate-nya selalu di bawah angka minimum untuk impas:

| Stop loss (target 3%) | Win rate minimum supaya impas | Win rate GABUNGAN 2021–2023 / 2024–2025 / 2025–2026 |
|---|---:|---|
| 1% | 45% | 26% / 34% / 24% |
| 2% | 56% | 39% / 46% / 33% |
| 3% | 63% | 46% / 53% / 40% |
| 4% | 69% | 51% / 59% / 46% |

(Pegang maksimal 5 hari. Masuk acak dan Momentum angkanya mirip, lihat `main/tp3_table.csv`.)

---

## 2. Kenapa? Tiga penyebab sederhana

### 2.1 Stop loss 1–2% terlalu sempit untuk saham-saham ini
Di saham likuid IDX, median gerak harian (tertinggi − terendah) **3,6%**. Harga sempat turun
≥1% dari close kemarin di **61% hari bursa**, ≥2% di 39% hari, ≥3% di 26% hari. Jadi SL 1% hampir
pasti kena oleh gerakan harian biasa, sebelum harga sempat naik 3%. Itu sebabnya win rate SL 1%
cuma 24–34%.

### 2.2 Biaya 0,8% memakan seperempat target 3%
Target 3% kotor = **+2,2%** bersih. SL 1% kotor = **−1,8%** bersih. Biaya membuat untung lebih
kecil dan rugi lebih besar. Dengan biaya 0, sebagian kombinasi berubah positif. Dengan biaya 0,4%,
sebagian kecil positif, tapi tidak konsisten antar periode.

### 2.3 Hasil bergantung pada urutan harga dalam satu hari, yang tidak terlihat di data harian
Kalau di satu hari harga menyentuh SL **dan** target, data harian tidak bisa memberi tahu mana yang
kena duluan:
- Versi utama (konservatif): SL dianggap kena duluan → **0 kombinasi positif**.
- Versi optimis: target dianggap kena duluan → GABUNGAN **9 kombinasi positif, hanya di
  2024–2025**; 2021–2023 dan 2025–2026 tetap 0.

Selisih sebesar ini berarti strategi SL/target sempit **sangat sensitif terhadap hal yang tidak
bisa dikendalikan** (siapa yang menyentuh duluan di dalam hari). Itu bukan "konsisten".

| Asumsi | Jumlah kombinasi positif (A 2021–23 / B 2024–25 / C 2025–26), per 64 kombinasi |
|---|---|
| Konservatif, biaya 0,8% (**utama**) | GABUNGAN 0/0/0 · Momentum 0/0/0 · Acak 0/0/0 |
| Optimis, biaya 0,8% | GABUNGAN 0/9/0 · Momentum 0/0/0 · Acak 0/0/0 |
| Optimis, biaya 0,4% | GABUNGAN 10/61/0 · Momentum 0/29/40 · Acak 0/15/0 |
| Konservatif, tanpa biaya | GABUNGAN 0/64/0 · Momentum 1/35/6 · Acak 4/30/0 |
| Optimis, tanpa biaya | GABUNGAN 62/64/27 · Momentum 62/64/64 · Acak 46/64/41 |

---

## 3. Uji pilih-lalu-cek (seperti yang dipilih user)

Kombinasi terbaik dipilih **hanya** dari 2021–2023, lalu dinilai apa adanya di periode berikutnya
(versi utama, biaya 0,8%):

| Aturan masuk | Dipilih dari 2021–2023 | 2021–2023 | 2024–2025 | 2025–2026 |
|---|---|---:|---:|---:|
| GABUNGAN | SL 1% / TP 5% / pegang 1 hari | −0,81% | −0,40% | −1,18% |
| MOMENTUM | SL 2% / TP 5% / pegang 1 hari | −0,78% | −0,74% | −0,83% |
| ACAK | SL 1% / TP 5% / pegang 10 hari | −0,74% | −0,68% | −1,09% |

(rata-rata net per trade; jumlah trade per periode 387–1.003)

- "Kombinasi terbaik" pun rugi di periode tempat ia dipilih.
- Peringkat 64 kombinasi antara 2021–2023 dan 2024–2025 **hampir tidak nyambung** untuk
  GABUNGAN (korelasi peringkat 0,10) dan Momentum (0,23). Kombinasi yang "bagus" di satu periode
  tidak bagus di periode lain.

---

## 4. Pola yang muncul (bisa dipercaya)

1. **2024–2025 periode terbaik untuk semua aturan masuk, termasuk masuk acak.** Itu efek pasar
   (IHSG naik), bukan efek aturan.
2. **GABUNGAN dan Momentum tidak lebih baik dari masuk acak** dengan SL/target yang sama.
   Konsisten dengan R1-B & R4.
3. **SL lebih lebar → win rate naik, tapi rugi per kekalahan juga naik.** Tidak ada titik manis
   yang mengalahkan biaya.

---

## 5. Kesimpulan & saran

- Ide "target 3%, SL kecil, yang penting konsisten" **tidak terbukti** di data 2021–2026 dengan
  saham likuid IDX. SL 1–2% terlalu sempit untuk volatilitas saham-saham ini, dan biaya 0,8%
  terlalu besar dibanding target 3%.
- Mengubah angka SL/target **tidak bisa** membuat aturan masuk yang tidak punya keunggulan menjadi
  untung. Yang harus ditemukan dulu adalah **aturan masuk yang lebih baik dari masuk acak**. Sampai
  sekarang belum ada (R1-B, R4, riset ini).
- Biaya sangat menentukan. Kalau fee broker riil jauh di bawah 0,8%, hasil membaik, tapi tetap
  tidak konsisten antar periode.
- Ini riset eksploratif dengan banyak kombinasi. Kalau nanti ada satu kombinasi yang kelihatan
  bagus di satu periode, itu **wajib** diuji di data forward baru sebelum dipakai.

---

## 6. Detail metodologi

- **Universe:** semua ticker `stock_prices` (`yahoo_history_incremental`) + `price_adjustments.json`
  (R1-B), hanya hari ketika rata-rata nilai transaksi 20 hari sebelumnya ≥ Rp30 miliar
  (*point-in-time*).
- **Aturan masuk:**
  - GABUNGAN: `ret_2d ≤ −5%` atau `dd_20d ≤ −20%`.
  - MOMENTUM: RSI14 Wilder > 60 (warm-up 150 hari).
  - ACAK: 3× jumlah sinyal GABUNGAN per ticker per tahun, seed 20261201.
  - Semua aturan: cooldown 10 hari bursa per ticker, entry di close t+1.
- **Exit harian:**
  - open ≤ SL → keluar di open;
  - open ≥ TP → keluar di open;
  - low ≤ SL → keluar di SL;
  - high ≥ TP → keluar di TP (versi optimis: target dicek sebelum SL);
  - kalau belum keluar sampai hari ke-H → keluar di close hari ke-H.
- **Periode:** A 2021-09-02..2023-12-29 · B 2024-01-02..2025-11-28 · C 2025-12-01..2026-11-20.
- **Reproduksi:**
  ```bash
  python3 quant/research_sltp/run_sltp.py                                   # utama
  SLTP_TIE=tp SLTP_FEE=0.008 SLTP_TAG=optimis_fee08 python3 quant/research_sltp/run_sltp.py
  SLTP_TIE=tp SLTP_FEE=0.004 SLTP_TAG=optimis_fee04 python3 quant/research_sltp/run_sltp.py
  SLTP_TIE=sl SLTP_FEE=0.0   SLTP_TAG=konservatif_tanpa_biaya python3 quant/research_sltp/run_sltp.py
  SLTP_TIE=tp SLTP_FEE=0.0   SLTP_TAG=optimis_tanpa_biaya python3 quant/research_sltp/run_sltp.py
  ```
- **Keterbatasan:**
  - Data harian, bukan 15 menit, jadi urutan dalam hari tidak diketahui (diatasi dengan menampilkan
    versi konservatif & optimis).
  - Tanpa slippage tambahan di luar biaya 0,8%.
  - Universe 130 ticker dikumpulkan proyek (bukan seluruh IDX).

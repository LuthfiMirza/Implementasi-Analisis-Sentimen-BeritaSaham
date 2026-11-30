# Riset R4 - Uji Momentum OOS 2021-2025 (Akun Rp18 Juta)

> Eksekusi read-only: tidak mengubah kode live, MySQL, scheduler, Telegram, atau artefak R1-B.
> Amandemen terkunci: `60359ee` dan koreksi gate `e776b10`, sebelum hasil R4 dibuat.

## Vonis

**TIDAK LAYAK**. H7 P-OOS adalah gerbang wajib karena U1 dan RSI 60 dipilih memakai data 2024+.

| Hipotesis | Hasil | Status |
|---|---|---|
| H1 | PF 1.36; return +105.19% (syarat PF >= 1,50) | GAGAL |
| H2 | 2022 +6.04%, 2023 +15.52%, 2024 +31.42%, 2025 +27.45% | LULUS |
| H3 | selisih +0.254 pp; CI95 [-0.510, +1.026] pp | GAGAL |
| H4 | akun +105.19% vs IHSG +39.99%; trade +0.790% vs beli-diam +0.947% | GAGAL |
| H5 | PF 1.00; return +0.60% (syarat PF >= 1,30) | GAGAL |
| H6 | max drawdown -20.04% (batas -25%) | LULUS |
| H7 | PF 1.27; return +35.57%; n=158 (syarat PF >= 1,30, return > 0, n >= 30) | GAGAL |

## Ringkasan Awam (5 Kalimat)

1. U1 P-OOS (bukti baru 2021-2023) mengubah Rp18.000.000 menjadi Rp24.403.175 (+35.57%), tetapi PF 1.27 gagal tipis dari H7 sebesar 1,30.
2. U1 P-ALL mengubah Rp18.000.000 menjadi Rp36.934.039 (+105.19%), dengan drawdown terburuk -20.04% atau -Rp4.474.098.
3. Tahun terburuk U1 P-ALL adalah 2022 (+6,04%; seluruh 2022-2025 positif), tetapi hasil 2024-2025 adalah periode pemilihan saham dan bukan bukti baru.
4. U1 P-ALL mengalahkan IHSG +39.99% sebagai akun, tetapi rata-rata trade +0.790% masih kalah dari beli-diam +0.947%.
5. Untuk challenge Rp18 juta, statusnya TIDAK LAYAK: jangan pakai aturan Momentum saat ini dengan uang sungguhan karena H7, H1, H3, H4, dan H5 gagal setelah biaya.

## Sanity Check 15 Menit

- `n=25`, korelasi `0.6511`, selisih rata-rata `-0.746 pp`, kecocokan arah `80.00%`: **LANJUT** (batas |selisih| <= 1,0 pp dan arah >= 60%).
- Replay jurnal `trades` Momentum: `14` trade, maksimum selisih `0.0005 pp`; lolos batas <= 0,01 pp.
- Detail tiap sinyal: `output/research_r4/r4_sanity_15m.csv`.

## Hasil Utama

P-SEL (2024-2025) adalah informasi saja karena U1 dan RSI 60 dipilih dari periode ini; H7 hanya memakai P-OOS.

| Universe | Periode | Sinyal mentah | Trade | Final akun | Return | PF | Max DD | Avg net/trade | Paper live (n; rata-rata) |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| U1 | P-OOS | 435 | 158 | Rp24.403.175 | +35.57% | 1.27 | -20.04% | +0.680% | 309; +0.782% |
| U1 | P-SEL | 582 | 246 | Rp34.035.284 | +89.08% | 1.54 | -15.76% | +1.110% | 503; +1.144% |
| U1 | P-ALL | 1017 | 404 | Rp36.934.039 | +105.19% | 1.36 | -20.04% | +0.790% | 812; +0.946% |
| U1-ext | P-OOS | 199 | 91 | Rp10.915.426 | -39.36% | 0.49 | -39.36% | -1.340% | 166; -1.514% |
| U1-ext | P-SEL | 206 | 103 | Rp13.900.430 | -22.78% | 0.72 | -27.23% | -0.690% | 190; -0.844% |
| U1-ext | P-ALL | 405 | 192 | Rp6.952.429 | -61.38% | 0.58 | -68.11% | -0.980% | 356; -1.156% |
| U2 >= Rp100 miliar | P-OOS | 1127 | 232 | Rp8.233.178 | -54.26% | 0.59 | -66.50% | -1.020% | 826; -0.942% |
| U2 >= Rp100 miliar | P-SEL | 2222 | 405 | Rp26.368.831 | +46.49% | 1.16 | -22.03% | +0.340% | 1865; -0.096% |
| U2 >= Rp100 miliar | P-ALL | 3349 | 611 | Rp18.108.062 | +0.60% | 1.00 | -73.77% | -0.200% | 2685; -0.358% |

## Pembanding

- U1 P-ALL: IHSG +39.99% (CAGR +8.26%); beli-diamkan jendela sama +0.947% per trade; entry acak +0.540% per trade.
- Entry acak (200 per trade, seed 20261201, bootstrap 10.000): Momentum +0.794% vs acak +0.540%; selisih +0.254 pp, CI95 [-0.510, +1.026] pp.
- U1 P-ALL melewati 591 sinyal karena posisi ticker sama masih terbuka dan 22 karena tiga slot penuh; rincian sinyal mentah per ticker-tahun ada di `r4_summary.json`.

### Regime IHSG (Informasi, Bukan Filter)

| Kondisi saat trigger | Trade | Avg net/trade | Median | WR | PF |
|---|---:|---:|---:|---:|---:|
| IHSG <= MA20 | 111 | -0.422% | -0.758% | 43.24% | 0.86 |
| IHSG > MA20 | 293 | +1.255% | +0.547% | 54.95% | 1.65 |

## Sensitivitas

**RAPUH**: tidak semua sel mencapai PF >= 1,20; hasil sensitivitas tidak dipakai memilih parameter.

| Dimensi | Nilai | Trade | PF | Return akun | Max DD |
|---|---|---:|---:|---:|---:|
| fee | 0.4% | 404 | 1.59 | +159.26% | -18.77% |
| fee | 0.8% | 404 | 1.36 | +105.19% | -20.04% |
| fee | 1.2% | 404 | 1.16 | +51.46% | -23.71% |
| rsi | 55 | 527 | 1.23 | +94.04% | -31.17% |
| rsi | 60 | 404 | 1.36 | +105.19% | -20.04% |
| rsi | 65 | 293 | 1.37 | +83.26% | -18.36% |
| sl | -3.0% | 419 | 1.31 | +95.11% | -21.62% |
| sl | -3.5% | 404 | 1.36 | +105.19% | -20.04% |
| sl | -4.0% | 394 | 1.38 | +109.34% | -20.04% |
| pullback | 1.5% | 414 | 1.34 | +103.84% | -20.00% |
| pullback | 2.0% | 404 | 1.36 | +105.19% | -20.04% |
| pullback | 2.5% | 390 | 1.41 | +118.61% | -20.13% |
| activation | +1.0% | 430 | 1.23 | +72.53% | -20.04% |
| activation | +2.0% | 404 | 1.36 | +105.19% | -20.04% |
| activation | +3.0% | 378 | 1.40 | +118.22% | -20.04% |
| slots | 2 x Rp9 jt | 344 | 1.33 | +127.26% | -27.43% |
| slots | 3 x Rp6 jt | 404 | 1.36 | +105.19% | -20.04% |
| slots | 4 x Rp4.5 jt | 419 | 1.32 | +73.13% | -15.20% |

## Perbandingan R1-B GABUNGAN

| Strategi (P-ALL, Rp18 jt) | Trade | PF | Return akun | Max DD | Vonis |
|---|---:|---:|---:|---:|---|
| Momentum U1 | 404 | 1.36 | +105.19% | -20.04% | TIDAK LAYAK |
| GABUNGAN R1-B U1 | 611 | 0.74 | -85.55% | -89.34% | TIDAK LAYAK |
| GABUNGAN R1-B U2 | 640 | 0.85 | -54.00% | -73.42% | TIDAK LAYAK |

## Kualitas Data dan Keterbatasan

- Cache riset setelah `price_adjustments.json` (11 aturan): 130 ticker, 124,129 baris; `|ret| >= 15%` tetap 1,284 hari dan kandidat lompatan >35% tinggal 2 (dilaporkan, bukan dibuang otomatis): MINA 2025-03-10 +35.00%; SWID 2025-07-29 +35.00%.
- U1 dan RSI 60 dipilih dari data 2024+; P-SEL tidak boleh dibaca sebagai bukti OOS. U2 juga punya survivorship bias karena memakai ticker yang masih ada pada cache proyek.
- Simulator utama memakai bar harian D-close, sedangkan ground truth forward memakai 15 menit. Sanity lulus, tetapi perbedaan rata-rata tetap -0,746 pp dan sampel hanya 25 sinyal.
- Momentum dapat memicu sinyal hari beruntun; batas satu posisi per ticker dan tiga slot akun menyebabkan sinyal dilewati. Warm-up RSI 150 bar membuat periode awal ticker tidak selalu tersedia.
- Penyesuaian harga berlaku hanya pada salinan cache riset; tidak ada perubahan database atau data live.

## Implikasi Challenge Rp18 Juta

Challenge tetap ditunda. Momentum jauh lebih baik daripada GABUNGAN R1-B, tetapi bukti baru gagal H7 dan kontrol luas U2 gagal H5; jangan promosikan aturan ini, tambah filter regime, atau pilih parameter sensitivitas sebagai aturan live.

## Reproduksi

```bash
python3 -m pytest quant/research_r1/ -q
MPLCONFIGDIR=/tmp/r4-matplotlib PYTHONPYCACHEPREFIX=/tmp/r4-pycache python3 quant/research_r1/run_r4.py
```

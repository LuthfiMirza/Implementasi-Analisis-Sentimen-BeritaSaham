# HG1 — Hasil grid backtest 1 jam (8 Des 2026)

Aturan: `ATURAN_TERKUNCI.md` (dikunci sebelum dijalankan). Mesin: `grid_1h.py`. Hasil: `grid_results.csv`, `top10_verdict.csv`, `summary.json`.
20 saham likuid, bar 1 jam Yahoo 2023-11-13 s.d. 2026-12-07, 360 kombinasi, biaya 0,8%.

## Putusan: TIDAK ADA YANG LOLOS
- Setelah biaya: 0 dari 360 kombinasi positif di periode A, 0 dari 360 di periode B.
- Sebelum biaya: 157/360 sedikit positif, tetapi yang terbaik hanya +0,36% (A) / +0,42% (B) per trade, separuh dari biaya 0,8%.
- 10 teratas pilihan A: semuanya rugi di B (−0,38% s.d. −1,14% per trade); 0 lolos gerbang.
- Pengecekan mesin: long tanpa pemicu (E0) kotor −0,15%/trade, mendekati nol seperti seharusnya.

## Satu pola yang konsisten (informasi, bukan strategi)
Short setelah saham turun >=2% dari close kemarin (E2) berada di urutan atas sebelum biaya di A dan B:
penurunan cenderung berlanjut 1–3 hari. Long dengan pemicu sama (beli saat turun) termasuk yang terburuk
(−1,1%/trade net, PF 0,52). Short ritel di BEI praktis tidak tersedia, jadi gunanya hanya sebagai rem:
jangan buru-buru membeli saham yang sedang turun >=2% hari itu. Sejalan dengan kegagalan DD1.

## Yang tidak diuji
Fee lebih rendah (broker diskon), orderbook/broker summary, saham di luar 20 ini, batas ARA/ARB, likuiditas antrean.

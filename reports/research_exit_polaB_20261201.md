# Lab Strategi Keluar untuk Pola B "Hijau Kuat"

> **Tanggal**: 1 Desember 2026 · **Kode terkunci sebelum dijalankan**: `quant/research_r5/exit_lab_polaB.py` (commit `a6ea61c`)
> **Data**: pilih di 58 saham 2004–2020 (2.684 sinyal), cek di 130 saham 2021-09 → 2026-10 (1.382 sinyal).
> Beli close besok, biaya 0,8%, keluar di close, maksimal 40 hari.

## Hasil (rata-rata net per trade · median · % untung · lama pegang)

| Strategi keluar | 2004–2020 (pilih) | 2021–2026 semua | 2021–2026 IHSG ON | Des 2025–Okt 2026 |
|---|---|---|---|---|
| X00 tahan 20 hari (protokol sekarang) | +2,1% · −0,2% · 49% · 20h | +0,8% · −2,7% · 43% | +3,2% · −1,8% · 46% | −6,8% · 31% |
| X01 tahan 10 hari | +0,5% · −0,8% · 46% | +0,5% · −1,8% · 44% | +1,9% | −3,2% |
| **X02 tahan 40 hari (TERPILIH)** | **+4,1% · +0,6% · 51% · 40h** | +1,7% · −4,2% · 43% | **+6,9%** · −2,4% · 46% | **−15,3%** · 24% |
| X03 trailing 5% | +0,2% · 34% · 10h | +0,5% | +1,3% | −1,0% |
| X04 trailing 8% | +1,4% · 38% · 18h | +2,0% · 36% · 12h | +3,7% | −1,6% |
| X05 trailing 12% | +2,4% · 43% · 27h | **+2,6%** | +5,4% | −3,5% |
| X06 trailing 3×ATR | +2,9% · 42% · 26h | +2,1% | +5,1% | −8,1% |
| X07 close < MA5 | −0,6% · 28% · 4h | +0,6% | +1,3% | **−0,2%** |
| X08 close < MA10 | +0,1% · 32% · 8h | +1,5% | +2,6% | −0,6% |
| X09 RSI >75 lalu <70 ("jenuh beli") | +2,1% · 52% · 30h | +0,6% · 46% | +4,5% | −11,5% |
| X10 keluar pita atas Bollinger | +1,1% · **60%** · 19h | +0,4% · 57% | +3,0% · 60% | −7,7% · 46% |
| X11 untung ≥10% lalu tembus low kemarin | +1,9% · 58% · 30h | +0,8% · 57% | +4,3% · 60% | −9,0% · 44% |
| X12 target +10% | +1,4% · 60% | −0,8% · 59% | +1,5% · 63% | −8,7% |
| X13 target +15% | +2,0% · 55% | −0,7% | +2,0% | −10,0% |
| X14 trailing 8% + SL −8% | = X04 (SL tidak pernah kena duluan) | | | |
| X15 RSI>75 lalu <70 + SL −8% | +1,4% | +1,8% | +3,9% | −4,1% |

Aturan pilih (terkunci): rata-rata tertinggi di 2004–2020 dengan median > 0 → **X02 tahan 40 hari**.

## Temuan

1. **Strategi "jenuh beli" (X09–X13) menang sering (55–63%), tapi rugi besar di pasar turun.** Strategi ini
   hanya tahu kapan keluar saat harga **sudah naik**. Kalau harga tidak pernah naik, posisi dipegang
   sampai 40 hari sambil terus turun. Tahun Des 2025–Okt 2026: −7% s/d −12% per trade.
2. **Yang paling melindungi di tahun buruk adalah keluar saat tren rusak**: close < MA5 (−0,2%),
   close < MA10 (−0,6%), trailing 5–8% (−1% s/d −1,6%). Bandingkan dengan tahan 20 hari (−6,8%) atau
   40 hari (−15,3%).
3. **Saat IHSG tren naik, semua strategi positif rata-ratanya**, dan yang memegang lebih lama menang
   paling besar (tahan 40 hari +6,9%, trailing 12% +5,4%). Saat pasar turun, memegang lama paling sakit.
4. **Strategi terpilih (tahan 40 hari)** lolos di 2021–2026 secara rata-rata (+1,7%, IHSG ON +6,9%),
   tapi **paling buruk di tahun turun** (−15,3%). Tanpa filter IHSG strategi ini berbahaya.
5. **Pola keseluruhan**: keuntungan pola B datang dari sedikit trade yang naik besar. Jadi strategi keluar
   yang baik adalah yang **memotong rugi cepat** saat tren gagal dan **membiarkan untung jalan** saat tren
   berhasil, bukan yang mencoba menjual di puncak.

## Kombinasi yang masuk akal (HIPOTESIS untuk forward test, belum terbukti)

Gabungan "potong cepat + biarkan jalan", misalnya trailing 8–12% atau close < MA10, **hanya saat filter IHSG ON**.
Ini dipilih setelah melihat data 2021–2026, jadi hanya boleh diuji di data mulai Desember 2026
(amandemen bertanggal di `docs/research/FORWARD_PATTERNS_PROTOCOL.md`), bukan langsung dipakai.

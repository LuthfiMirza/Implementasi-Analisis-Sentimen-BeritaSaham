# PC1 — Antrean beli di support setelah jatuh tajam (protokol terkunci)

Dikunci: **2026-12-02**, SEBELUM script dijalankan. Tidak ada parameter yang disetel setelah melihat hasil.
Script: `quant/research_pc1_postcrash_support.py`. Jalankan **sekali**; hasil apa pun dicatat, termasuk gagal.

## Asal ide
Tanda manual BUMI/DEWA/ENRG/BRPT (Sep–Des 2026): setelah jatuh tajam 16 Okt, membeli di area low
memberi +7% (net biaya), sedangkan sebelum itu (turun pelan) ≈ 0% bahkan di low persis.
Itu SATU kejadian pasar dengan 4 saham yang berkorelasi, jadi hanya hipotesis. Uji ini memakai saham & tahun lain.

## Hipotesis (H1)
Antrean beli di area support setelah hari jatuh tajam bervolume besar menghasilkan net positif,
dan lebih baik daripada antrean beli di support yang sama pada saham yang turun pelan (tanpa jatuh tajam).

## Data & semesta
- `stock_prices` harian (canonicalize, tanpa source seed), 107 saham aktif dengan ≥250 bar, periode pembentukan sinyal 2021-01-01 s/d data terakhir.
- **Dikeluarkan:** BUMI, DEWA, ENRG, BRPT (asal ide). 
- Likuid: median nilai transaksi (close×volume) 60 hari sebelumnya ≥ Rp20 miliar; harga kemarin ≥ 50.

## Sinyal (kelompok UJI)
1. Hari t0: close/close kemarin − 1 ≤ −7% **dan** volume ≥ 2× rata-rata volume 20 hari sebelumnya. Satu event per saham per 10 hari bursa (yang pertama).
2. Stabil: pada hari t0+2, min(low t0+1, low t0+2) ≥ low t0 × 0,98 (tidak menembus low t0 lebih dari 2%).
3. Support S = min(low t0..t0+2). Antrean beli = floor_tick(S × 1,01), berlaku hari t0+3 … t0+12 (10 hari bursa).
4. Isi: hari pertama dengan low ≤ antrean; harga isi = min(antrean, open). Batal jika harga isi < floor_tick(S × 0,975) atau ada close < S × 0,975 sebelum terisi.
5. Biaya 0,8% round-trip dikurangkan dari tiap trade.

## Keluar (aturan terkunci chart, versi harian, konservatif)
- Stop awal = floor_tick(entry × 0,95). Di hari isi: jika low ≤ stop awal → keluar di stop awal (−5%); puncak awal = entry (high hari isi diabaikan).
- Hari berikutnya: stop = floor_tick(puncak × (1 − pct)); pct = 5%, jadi 2,5% setelah puncak ≥ entry × 1,10. Stop dicek terhadap puncak SEBELUM bar itu; open ≤ stop → keluar di open; low ≤ stop → keluar di stop. Lalu puncak = max(puncak, high).
- Maksimal 40 hari bursa setelah isi → keluar di close. Trade yang belum selesai di akhir data dibuang.

## Kontrol (kelompok PEMBANDING: support di saham turun pelan, tanpa jatuh tajam)
Hari pivot p dengan: low p = low terendah 10 hari (p−9..p); close p < MA20; tidak ada hari ≤ −7% dalam 25 hari sebelum p; likuid sama.
Stabil, S, antrean, isi, batal, biaya, dan keluar SAMA PERSIS dengan kelompok uji, dengan t0 diganti p.

## Kriteria lolos (semua harus terpenuhi)
1. Rata-rata net kelompok uji > 0 dan batas bawah CI 95% (bootstrap klaster per minggu t0, 5.000 kali) > 0.
2. Rata-rata net uji − rata-rata net kontrol ≥ 1,0 poin persen.
3. Rata-rata net > 0 di ≥ 3 tahun kalender yang masing-masing ≥ 20 trade.
4. Tetap > 0 setelah membuang klaster tanggal t0 terbesar (mis. 16 Okt 2026, Mar 2020 dsb.).
5. n trade terisi ≥ 60.

Jika salah satu gagal → H1 **tidak terbukti**; tidak boleh diubah-ubah parameternya untuk "mencari yang lolos".

## HASIL (dijalankan sekali, 2026-12-02) — H1 TIDAK TERBUKTI

| | n | rata-rata net | median | menang | CI 95% (klaster minggu) |
|---|---|---|---|---|---|
| Uji: antrean di support setelah jatuh tajam | 72 | **−1,05%** | −1,47% | 37,5% | −2,39 … +0,32 |
| Kontrol: support di saham turun pelan | 3.424 | −0,98% | −2,70% | 29,8% | −1,38 … −0,56 |

- Selisih uji − kontrol = **−0,07 poin** (syarat ≥ +1,0). Per tahun uji: 2022 −1,67, 2023 −0,97, 2024 −1,45, 2025 −0,00, 2026 −1,59 (tidak ada tahun positif). Tanpa klaster terbesar (18 Mar 2025, 4 saham): −0,76%.
- Kriteria: 1 gagal, 2 gagal, 3 gagal, 4 gagal, 5 lolos (n=72). **LOLOS = tidak.**

### Catatan keterbatasan (bukan alasan untuk mengubah aturan)
- Keluar versi harian sengaja konservatif (high hari isi diabaikan, stop −5% bila low hari isi menyentuhnya), jadi level absolut lebih rendah daripada mesin 5 menit di chart. Uji vs kontrol memakai keluar yang sama, jadi perbandingan relatifnya tetap sah.
- Syarat "stabil" meloloskan hanya 3 event Okt–Des 2026: setelah 16 Okt pasar jatuh lagi 19 Okt, sehingga low t0 tertembus. Episode yang menginspirasi ide ini nyaris tidak tertangkap aturan mekanis. Memperbaikinya = varian baru di data yang sama, jadi dilarang kecuali dengan data baru.
- Ini mengonfirmasi riset intraday lama (IL1/IL2): tidak ada aturan entry mekanis yang lolos. Satu-satunya jalur yang tersisa = uji maju diskresioner (tanda Beli yang dipasang saat kejadian, aturan jual terkunci).

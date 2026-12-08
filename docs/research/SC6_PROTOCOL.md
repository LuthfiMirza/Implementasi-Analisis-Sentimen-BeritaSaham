# SC6 — Skor Saham & 10 Teratas: aturan (dikunci 8 Des 2026, sebelum peringkat pertama dihitung)

**Peringkat, belum terbukti.** Rumus tetap, bukan model AI, jadi tidak disebut "AI Score".

## Tidak ada backtest

Data fundamental hanya ada versi hari ini; memakainya untuk tanggal lampau berarti mengintip masa
depan. Satu-satunya bukti yang sah adalah **uji maju** lewat rapor SC2.

## Semesta (per hari D)

`idx_daily_summaries` resmi, papan 1/2/5, `previous` > 10, ada transaksi pada D, rata-rata nilai
transaksi 20 hari (sampai D) ≥ Rp10 miliar, punya return 126 hari bursa tanpa baris bolong, dan
minimal 2 dari 3 angka fundamental (ROE, PER, PBV).

## Komponen (0–100) dan bobot

| Komponen | Bobot | Cara hitung |
|---|---|---|
| Momentum | 45% | peringkat persentil return 126 hari (berantai close/previous), definisi R6 |
| Fundamental | 30% | rata-rata peringkat: ROE tinggi bagus; PER rendah bagus; PBV rendah bagus. PER/PBV ≤ 0 = 0 |
| Likuiditas | 15% | peringkat rata-rata nilai transaksi 20 hari |
| Sentimen berita | 10% | 50 + 50 × (positif − negatif) ÷ jumlah, berita 30 hari sampai D 16:00 WIB, judul sama dihitung sekali; kurang dari 3 berita = 50 |

Peringkat persentil dihitung di dalam semesta hari itu (seri = rata-rata). Skor = jumlah berbobot.
Seri skor: kode alfabetis.

Bobot dipilih dengan pertimbangan, **tidak dioptimasi**: momentum paling besar karena R6 satu-satunya
yang pernah unggul; sentimen paling kecil karena SC3 tidak menemukan efek yang terbukti.

## Rem IHSG dan Smart Pick

Rem = IHSG SMA50 > SMA200 pada close D (R5). Bila data IHSG belum sampai D, rem dianggap tidak
diketahui dan Smart Pick kosong. Smart Pick = 10 teratas **hanya bila** rem hidup.

## Pencatatan ke rapor

Sekali per minggu kalender (data resmi pertama yang tercatat tepat waktu): sumber `skor_top10`
(10 teratas, apa pun kondisi IHSG) dan `smart_pick` (hanya bila rem hidup). Yang terlambat melewati
batas 09:00 tidak dicatat. Tidak ada pengisian surut.

## Gerbang label "rekomendasi"

Paling cepat 6 bulan dan ≥ 100 pick selesai: hasil bersih (biaya 0,8%) > 0, mengalahkan beli acak,
dan batas bawah interval > 0 pada horizon 10 hari. Sebelum itu label tetap "peringkat, belum
terbukti". Mengubah bobot = versi baru (`sc6_v2`) dan hitungan uji maju mulai dari nol.

Peringatan dari R6: keranjang momentum pernah turun hampir −54% dari puncak.

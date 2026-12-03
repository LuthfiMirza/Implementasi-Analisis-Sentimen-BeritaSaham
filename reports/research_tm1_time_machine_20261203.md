# Laporan TM1 — Time Machine: uji 12 strategi, profil risiko, dan uji kejujuran peluang

Tanggal: 3 Des 2026. Rencana dan semua amandemen: `docs/research/TM1_PLAN_time_machine_uji_strategi.md`
(A1–A4, masing-masing di-commit sebelum tahapnya dijalankan). Kode: `quant/research_tm1/` (19 test).
Angka: `output/research_tm1/`. Data dibekukan 2 Des 2026 (SHA-256 harga
`9105fb8b7a8c…aedabb`, IHSG `898e107d…9e2a13f`).

---

## 1. Jawaban singkat

**"Gimana caranya biar untung, bisa tahan beberapa hari?"** Belum ketemu. Dari 11 aturan beli yang
dinilai per trade (7 aturan kita yang bisa diputar ulang + 5 setup harian dari skill), tidak ada yang lolos
setelah biaya 0,8%. Yang paling mendingan, Pola B (hijau kuat) dan breakout 20 hari, hasilnya tidak bisa
dibedakan dari beli di hari acak.

**"Kenapa sering kena trailing 2% tapi tetap rugi?"** Trailing aktif setelah naik +2% lalu jual saat turun 2%
dari puncak. Kalau puncaknya cuma +2–5%, jualnya di sekitar harga beli dan habis dimakan biaya. 60 dari
154 trade "kena trailing" di /trades rugi bersih. Menggeser trailing atau mengunci untung di +3% tidak
menolong di data 5 tahun; masalahnya ada di sinyal beli.

**"Time machine seperti di skill, bisa dipakai?"** Mesinnya sudah jadi dan jalan, tetapi **angka peluangnya
gagal uji kejujuran**: saat mesin bilang peluang kena target 54%, kenyataannya 38%. Jadi angka peluang
tidak boleh ditampilkan sebagai patokan beli.

**Satu-satunya keunggulan yang terbukti** tetap keranjang 10 saham momentum + filter tren IHSG (S7):
Rp18 jt → Rp39,4 jt (2021–2026) sementara IHSG turun, tetapi pernah turun 53,8% dari puncak.

---

## 2. Tabel utama 12 strategi (T3)

Saham likuid (rata-rata transaksi 20 hari sebelumnya ≥ Rp30 M), sinyal di close t, beli close t+1, biaya
0,8%. P1 = sinyal 2021-09-02 → 2023-12-29 (bukti utama), P2 = 2024-01-02 → 2026-12-02.
"Acak" = beli di hari acak, saham dan periode sama, cara jual sama.

| No | Strategi | Trade | Net P1 | Net P2 | Net semua | PF | Acak | Selisih vs acak (CI99 bawah) | Lulus | Vonis |
|---|---|---|---|---|---|---|---|---|---|---|
| S1 | GABUNGAN | 5.570 | −1,03% | −1,19% | −1,16% | 0,65 | −0,92% | −0,24 (−0,49) | L1 | TIDAK LAYAK (vonis lama tetap) |
| S2 | MOMENTUM RSI>60 | 4.863 | −0,68% | −0,45% | −0,53% | 0,80 | −0,76% | +0,24 (−0,02) | L1 | TIDAK LAYAK (vonis lama tetap) |
| S3 | BOTTOM_REBOUND | 3.290 | −0,64% | −0,83% | −0,78% | 0,70 | −0,82% | +0,04 (−0,29) | L1 | TIDAK LAYAK |
| S4 | TINS bottom-to-top | 3.523 | −0,86% | −1,16% | −1,07% | 0,61 | −0,90% | −0,17 (−0,43) | L1 | TIDAK LAYAK |
| S5 | Pola A (jenuh jual) | 459 | +1,21% | −0,50% | −0,19% | 0,98 | −1,82% | +1,63 (−0,86) | L1 | info; vonis = uji maju |
| S6 | Pola B (hijau kuat) | 1.382 | +1,49% | +0,58% | +0,81% | 1,10 | +0,31% | +0,50 (−1,10) | L1 L2 L5 L6 | info; vonis = uji maju |
| S7 | Keranjang R6 | portofolio | — | — | — | — | — | persentil 94 vs keranjang acak | — | vonis lama tetap |
| S8 | Breakout 20 hari | 1.560 | −0,71% | +0,94% | +0,36% | 1,08 | −0,49% | +0,85 (−0,06) | L1 L5 L6 | TIDAK LAYAK |
| S9 | Bull flag | 807 | −1,27% | −0,56% | −0,78% | 0,85 | −0,50% | −0,28 (−1,55) | L1 | TIDAK LAYAK |
| S10 | Reclaim MA20 | 1.785 | −0,34% | −0,94% | −0,73% | 0,84 | −0,53% | −0,20 (−0,95) | L1 | TIDAK LAYAK |
| S11 | Oversold RSI<30 | 576 | −1,39% | −0,47% | −0,74% | 0,87 | −1,17% | +0,43 (−1,11) | L1 | TIDAK LAYAK |
| S12 | Oversold bounce | 527 | −1,52% | −1,80% | −1,72% | 0,68 | −1,10% | −0,61 (−2,09) | L1 | TIDAK LAYAK |

Syarat: L1 jumlah trade cukup, L2 untung di P1 dan P2, L3 PF ≥ 1,3, L4 unggul dari acak (CI99), L5 tetap
untung tanpa 5 trade terbaik, L6 untung dirata-rata per tanggal. Tidak ada yang mencapai L3 maupun L4.

Catatan informasi (bukan aturan baru):
- Biaya 0,4% tidak menyelamatkan S1–S4. S6 jadi +1,21%, S8 +0,76%.
- Saham asal masing-masing: S1 −0,64%, S2 +0,51% (PF 1,22), S3 −0,12%, S4 −0,89%. Saham asal adalah tempat
  aturan itu lahir, jadi bukan bukti.
- Saat IHSG MA50 > MA200, hasil jauh lebih baik: Pola A +2,96% vs −2,11%, Pola B +3,16% vs −3,02%, Reclaim
  MA20 +0,49% vs −2,38%. Terlihat setelah hasil keluar; dicek lewat data uji maju Pola A/B yang sudah
  mencatat tren IHSG, bukan dijadikan aturan sekarang.
- S7: P1 Rp18 → 24,0 jt (CAGR 13,5%, DD −25,8%); P2 Rp18 → 28,2 jt (CAGR 17,5%, DD −53,8%; IHSG −10,3%/thn).
  Tanpa 3 saham penyumbang terbesar, P2 rugi Rp2,4 jt.

## 3. Kalibrasi mesin (T2)

Mesin TM1 mereproduksi riset lama di data beku yang sama, jadi angka di atas bisa dipercaya sebagai hasil
aturan yang sama:

| Uji | Hasil | Acuan |
|---|---|---|
| S1 portofolio R1-B | 611 trade, −0,440% | 611, −0,440% |
| S1 sinyal mentah | 1.419 (0 beda) | 1.419 |
| S2 portofolio R4 | 404 trade, +0,79%, 1.017 sinyal | sama |
| S5 / S6 daftar sinyal | 459 / 1.382, identik | `run_patterns.features` |
| S7 | Rp39.384.926,85 | Rp39.384.927 |

Info harian vs 15m (26 Agu–2 Des): saham luas memenuhi ambang lama (korelasi 0,67–0,76, arah sama 73–80%).
Saham asal S2–S4 tidak (n hanya 8–16).

## 4. Profil risiko (T4)

Akun Rp18 jt, 25% ekuitas per trade, lot 100, biaya sudah dihitung. 100 trade diambil acak dari trade
nyata, 10.000 kali (amandemen A2: mengacak urutan saja tidak mengubah modal akhir).

| Strategi | Modal akhir (tengah) | Peluang rugi | Turun terdalam (tengah / 5% terburuk) | Rugi beruntun tengah |
|---|---|---|---|---|
| S1 | Rp13,3 jt | 96% | −31% / −46% | 7 |
| S2 | Rp15,6 jt | 81% | −22% / −36% | 7 |
| S3 | Rp14,4 jt | 91% | −25% / −38% | 7 |
| S4 | Rp13,7 jt | 97% | −28% / −41% | 8 |
| S5 | Rp15,0 jt | 64% | −46% / −69% | 6 |
| S6 | Rp18,7 jt | 48% | −43% / −67% | 7 |
| S8 | Rp18,7 jt | 45% | −27% / −47% | 7 |
| S9 | Rp14,1 jt | 76% | −37% / −58% | 8 |
| S10 | Rp14,4 jt | 77% | −33% / −53% | 7 |
| S11 | Rp14,1 jt | 75% | −39% / −61% | 6 |
| S12 | Rp11,1 jt | 93% | −45% / −65% | 8 |
| S7 (12 bulan) | Rp21,0 jt | 30% | −11% / −40% (akhir bulan) | 1 bulan |

Grafik: `output/research_tm1/t4_risk.png`. Simulasi menganggap trade berjalan bergantian; trade di tanggal
yang sama cenderung rugi bersama, jadi kenyataannya bisa lebih buruk.

## 5. Bedah trailing stop (eksplorasi atas pertanyaan user, di luar uji terkunci)

239 trade /trades dengan exit jujur 15m (Agu–Nov 2026):

| Puncak sebelum jual | Trade | Net rata-rata |
|---|---|---|
| +2–3% | 32 | −1,09% |
| +3–5% | 56 | −0,04% |
| +5–10% | 50 | +3,21% |
| > +10% | 16 | +9,08% |
| Kena stop loss | 85 | −5,54% (83 rugi > 3,5%, stop dicek di close + gap) |

Impas butuh menang 76%, kenyataannya 64%. 1.120 variasi cara jual (stop 3,5/5/8%/tanpa, 7 jenis trailing,
kunci +3%, tahan 3–20 hari) pada 5 strategi: trailing 2%/2% termasuk terburuk, kunci +3% memperburuk di
semua strategi, tahan lebih lama/stop lebar membaik. Tetapi GABUNGAN terbaik (+1,26%) kalah dari beli hari
acak tahan 20 hari di 11 saham yang sama (+2,54%). Dari 1.120 percobaan pasti ada yang bagus karena
kebetulan, jadi tidak ada aturan yang diubah.

## 6. Time machine dan uji kejujurannya (T5, T6)

**T5:** `python3 quant/research_tm1/timemachine.py BUMI --stop 7 --target 10 --hari 10` menyusun 10.000
jalur dari potongan 5 hari berurutan data saham itu, urutan dalam hari konservatif (gap dulu, stop sebelum
target). Di contoh BUMI/DEWA, sebagian besar rencana rata-rata rugi dan hasilnya berubah tanda tergantung
jendela 120/250/750 hari.

**T6 (gerbang):** 20 saham likuid acak, tanggal tiap 10 hari bursa, 3 rencana (+5/−5 5h, +10/−7 10h,
+20/−10 20h); di tiap titik mesin hanya diberi data sebelum tanggal itu. Jendela dipilih di P1, diuji di P2.

| Jendela | P1 selisih rata / kelompok terburuk | P2 selisih rata / kelompok terburuk |
|---|---|---|
| 120 hari (terpilih di P1) | 3,1 / 9,4 | 5,0 / **15,8** → GAGAL |
| 250 hari | 5,3 / 10,8 | 3,8 / 15,6 |
| 750 hari | 8,1 / 12,9 | 2,7 / 4,8 |

Syarat lulus: selisih rata-rata ≤ 5 poin dan tidak ada kelompok (≥ 30 titik) > 10 poin. Jendela 120 di P2:
mesin bilang 45% → nyata 35%, 54% → 38%. Semakin optimis, semakin salah. Jendela 750 lolos di P2 tetapi
gagal di P1; memilihnya sekarang sama dengan memilih setelah melihat jawaban.

Info: mesin sedikit lebih baik daripada satu angka sama untuk semua saham di P2 (skor Brier +4…+11%), tapi
negatif untuk rencana 10–20 hari di P1, dan hampir sama dengan sekadar menghitung frekuensi kejadian nyata.
Titik yang rata net prediksinya positif di ketiga jendela, hasil nyatanya tetap rugi (P1 −2,75%, P2 −1,02%).

Grafik: `output/research_tm1/t6_calibration.png`.

## 7. Keterbatasan

- 130 saham yang masih ada di 2026 (survivorship); hasil cenderung terlalu bagus.
- Exit harian tidak tahu urutan dalam hari; stop `D-close`; dicek ke 15m hanya ±3 bulan.
- ARB beruntun, suspensi, antrean, fraksi harga tidak dimodelkan.
- S1–S6 lahir dari data 2024–2026 di saham tertentu; P2 dan saham asal bukan bukti.
- Banyak uji sekaligus; L4 memakai CI99 karena itu.
- Titik T6 tidak saling bebas (tanggal sama bergerak bersama, horizon tumpang tindih). Jendela 750 hari
  belum penuh di P1.

## 8. Rekomendasi

1. **Jangan pakai uang riil** untuk strategi S1–S12 mana pun. Tidak ada yang layak dibuat protokol uji maju baru.
2. **Pola A/B dan keranjang R6 tetap uji maju** sesuai protokol, tidak diubah karena TM1. Evaluasi tren
   IHSG sebagai pembeda nanti dari data uji maju itu.
3. **Jangan menggeser trailing** (2% → 3%, kunci +3%) sebagai solusi.
4. **T8 (halaman Rencana Trade):** boleh dibuat hanya sebagai alat disiplin, **tanpa angka peluang dan
   tanpa vonis "condong untung"**: hitung lot dari rugi maksimum, titik impas setelah biaya, riwayat rencana
   yang sama dengan label "bukan ramalan", profil risiko, peringatan likuiditas/tren IHSG/data kurang.
   Menunggu persetujuan user; ditulis sebagai `TM2_PLAN_halaman_rencana_trade.md`.

## Reproduksi

```bash
python3 -m pytest quant/research_tm1/ -q
python3 quant/research_tm1/data.py          # snapshot beku (dibuat sekali)
python3 quant/research_tm1/t2_calibration.py
python3 quant/research_tm1/run_t3.py
python3 quant/research_tm1/run_t4.py
python3 quant/research_tm1/t6_honesty.py
```

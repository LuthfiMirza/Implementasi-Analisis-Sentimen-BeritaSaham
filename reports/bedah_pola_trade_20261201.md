# Bedah Pola Trade — Kenapa Ada yang Profit dan Ada yang Rugi?

> **Tanggal**: 1 Desember 2026
> **Data**: 248 trade paper forward yang sudah dihitung jujur (`honest_method='exit_engine_v1_15m'`,
> entry 26 Agu – 27 Nov 2026), hasil setelah biaya 0,8% (`honest_pnl_percent_net`), indikator saat
> entry (`indicators_snapshot`), dan IHSG harian (`^JKSE` via yfinance).
> **Sifat**: analisis **deskriptif / eksploratif**. Ini menjelaskan apa yang SUDAH terjadi, **bukan**
> aturan trading baru. Pola di sini ditemukan dari data yang sama yang dianalisis, jadi belum
> boleh dipakai sebelum diuji di data baru (lihat §6).

---

## 0. Kenapa yang dianalisis 248 trade, bukan 639?

| Jenis | Jumlah | Dipakai? | Alasan |
|---|---:|---|---|
| Paper forward yang dihitung jujur | **248** | **Ya** | Satu-satunya data dengan harga keluar yang terbukti benar (replay bar 15 menit) |
| Backtest lama (`SIMULASI`) | 370 | Tidak | Dibuat skrip lama, strategi tumpang tindih, biaya belum dipotong; sudah digantikan uji R1-B/R4 |
| Paper forward tanpa data 15m / skala harga salah | 15 | Tidak | Tidak bisa diverifikasi / data salah |
| Transaksi riil | 6 | Tidak (terlalu sedikit untuk pola) | 4 di antaranya keputusan manual BUMI/DEWA |

Kalau pola dicari dari 370 backtest lama, hasilnya akan menjelaskan **bug pencatatan**, bukan pasar.

---

## 1. Temuan utama dalam satu kalimat

**Untung atau ruginya sebuah trade hampir tidak ditentukan oleh ciri saham saat dibeli, tapi oleh
apa yang dilakukan pasar 1–2 hari SETELAH dibeli. Dan semua saham di daftar ini bergerak
bersamaan, jadi 8–11 posisi di hari yang sama sebenarnya cuma satu taruhan.**

---

## 2. Bukti 1 — Trade di tanggal yang sama menang bersama atau kalah bersama

Dari 31 tanggal yang punya ≥4 trade:
- **6 tanggal kalah semua**, 2 tanggal menang semua, sisanya campuran tapi condong ke satu arah.
- Korelasi hasil sebuah trade dengan **rata-rata trade lain yang masuk di tanggal yang sama = 0,52**.
  Ini faktor paling kuat dari semua yang diukur.
- Korelasi return harian antar 11 saham GABUNGAN (Sep–Nov 2026) rata-rata **0,51**. Saham-saham ini
  (Bakrie: BUMI/DEWA/ENRG; Barito: BRPT/PTRO; RAJA; INET; PSAB) naik-turun hampir serempak.

### Tanggal terbaik

**Entry 11 Nov 2026 — 9 trade, rata-rata +4,62%, 8 dari 9 untung.**
ENRG +7,67%, DEWA +6,89%, RAJA +5,93%, BUMI +5,87%, PACK +5,74%, PTRO +3,64%, BUMI +3,27%,
BRPT +3,12%, TINS −0,52%. Semua keluar lewat trailing stop **12 Nov**, hari ketika **IHSG naik
+2,7%** (lalu +1,8% tanggal 13 Nov).

**Entry 26 Nov 2026 — 6 trade, rata-rata +5,11%.**
DEWA +12,76%, PTRO +9,38%, ENRG +3,79%, BRPT +3,42%, RAJA +2,08%, INET −0,80%.
IHSG sesudahnya: 27 Nov **+1,8%**, 30 Nov **+1,1%**.

### Tanggal terburuk

**Entry 29 Okt 2026 — 8 trade, rata-rata −6,49%, semua kalah.**
BRPT −7,76%, PTRO −7,63%, ENRG −7,57%, RAJA −7,50%, INET −6,42%, PSAB −5,78%, BUMI −4,93%,
DEWA −4,34%. Hampir semua kena stop loss di **hari pertama** setelah entry (30 Okt). Konteksnya:
IHSG **−3,5%** pada 29 Okt, lalu **−0,8%** pada 30 Okt. Pasar sedang di tengah gelombang crash
(16 Okt −11,6%, 27 Okt −2,0%, 3 Nov −3,8%).

**Entry 5 Nov 2026 — 11 trade, rata-rata −5,36%, 10 dari 11 kalah.**
PTRO −7,65%, BRPT −7,36%, TINS −6,20%, ENRG −6,16%, DEWA −6,06%, BUMI −5,84%, INET −5,80%,
PSAB −5,61%, RAJA −4,48%, ESSA −4,43%; hanya SMGR +0,66%. Uniknya, **IHSG naik +2,2% pada hari
entry dan +0,4% esoknya**, tapi saham-saham kelompok ini tetap jatuh bersama keesokan harinya. Jadi
yang menentukan bukan hanya IHSG, tapi juga **sentimen kelompok saham konglomerasi** ini sendiri.

**Perhatikan:** kerugian di hari buruk (−5% s/d −7,8% per trade) **lebih dalam dari stop loss
−3,5%**. Penyebabnya harga dibuka gap-down di pagi hari, ditambah biaya 0,8%. Ini yang membuat
satu hari buruk bisa menghapus untung beberapa hari baik.

---

## 3. Bukti 2 — Hasil mengikuti IHSG keesokan harinya

| IHSG hari bursa setelah entry | n | Win rate | Rata-rata net |
|---|---:|---:|---:|
| Turun > 1% | 48 | 25% | **−2,28%** |
| Turun 0–1% | 56 | 30% | −1,57% |
| Naik 0–1% | 68 | 31% | −1,68% |
| **Naik > 1%** | 76 | **68%** | **+2,05%** |

Strategi ini **hanya untung kalau pasar memantul kuat (>1%) segera setelah dibeli**. Kalau pasar
cuma datar atau naik tipis, tetap rugi, karena stop loss dan biaya. Masalahnya: **saat membeli,
kita belum tahu besok IHSG naik >1% atau tidak.**

---

## 4. Bukti 3 — Ciri saham saat dibeli hampir sama antara yang menang dan yang kalah

Semua ciri ini **sudah diketahui sebelum membeli**:

| Ciri saat entry | Median MENANG | Median KALAH | Korelasi dengan hasil |
|---|---:|---:|---:|
| RSI14 | 34,6 | 32,8 | 0,20 |
| Turun dari puncak 20 hari (`dd_20d`) | −23,6% | −28,0% | 0,23 |
| Return 2 hari (`ret_2d`) | −1,2% | −1,7% | 0,22 |
| Rasio volume vs MA20 | 0,86 | 0,92 | 0,13 |
| Ekor bawah candle (`lower_wick_pct`) | 2,4% | 2,5% | 0,14 |
| IHSG hari entry | +0,31% | +0,31% | 0,11 |
| Skor kualitas (grade) | 87 | 78,5 | 0,17 |

Bandingkan: korelasi dengan hasil trade lain di tanggal yang sama **0,52**, dengan IHSG esok hari
**0,26**. Ciri saat entry semuanya lemah (0,1–0,2), dan median menang/kalah hampir tidak beda.
Contohnya, di 29 Okt (semua kalah) dan 11 Nov (hampir semua menang), RSI saat entry sama-sama di
kisaran 23–45 dan drawdown sama-sama −20% s/d −50%. **Dari angka saat entry, dua hari itu nyaris
tidak bisa dibedakan.**

Ada satu arah samar yang konsisten: yang menang cenderung **jatuhnya sedikit lebih dangkal**
(RSI sedikit lebih tinggi, drawdown & ret_2d sedikit kurang negatif). Ini **hipotesis**, bukan
aturan (lihat §6).

---

## 5. Pola per saham & per bulan (deskriptif)

**Per saham (rata-rata net):** DSSA +2,14% (n=7), SMGR +1,08% (n=6), ESSA +0,53% (n=9),
BUMI +0,19% (n=41), DEWA −0,07% (n=37), RAJA −0,29% (n=25), PSAB −0,96%, INET −1,08%,
BRPT −1,54% (n=31), ENRG −1,66% (n=29), PTRO −1,71% (n=24), TINS −2,51% (n=9).
Saham yang paling sering muncul (BRPT/ENRG/PTRO) justru paling rugi. Saham yang lebih "tenang"
(SMGR/ESSA) sedikit lebih baik, tapi sampelnya kecil.

**Per bulan exit:** Agu +2,82% (n=7) · Sep −0,23% (n=33) · **Okt −1,69% (n=73, WR 29%)** · Nov −0,33% (n=135).
Oktober (crash) yang paling merusak.

**Hubungan dengan uji historis:** di R1-B (2021–2025), saham-saham yang sama juga paling rugi
(BRPT −Rp3,95 jt, PSAB, INET) dan RAJA satu-satunya yang positif. Konsisten.

---

## 6. Apa yang BOLEH dan TIDAK BOLEH disimpulkan

**Boleh (penjelasan):**
- Profit di tanggal tertentu terjadi karena pasar, dan kelompok saham ini, memantul kuat 1–2 hari
  setelah entry. Rugi terjadi karena pasar terus turun atau gap-down.
- Memegang banyak saham dari kelompok ini sekaligus **bukan** diversifikasi. Itu satu taruhan besar.
- Stop loss −3,5% di saham-saham ini sering terlewat jauh karena gap-down pagi hari.

**Tidak boleh (belum terbukti):**
- "Beli hanya kalau IHSG besok naik" → tidak bisa diketahui saat membeli.
- "Pakai filter RSI lebih tinggi / drawdown lebih dangkal / saham tertentu saja" → pola ini
  ditemukan dari 248 trade yang sama. Kalau langsung dijadikan aturan, itu mencari-cari pola di
  data yang sudah dilihat (*data snooping*). Uji R1-B juga sudah menunjukkan jenis sinyal
  `ret2d`/`drawdown` tidak ada yang konsisten positif di 2021–2025.

**Kalau mau dilanjutkan dengan benar**, kandidat hipotesis yang bisa **dikunci sekarang lalu diuji
di forward Des 2026 ke depan** (bukan di data lama):
1. *Batas korelasi*: maks 1 posisi per kelompok konglomerasi per hari (BAKRIE, BARITO, dst.).
   Tujuannya mengurangi risiko "satu taruhan", bukan menaikkan profit.
2. *Jatuh lebih dangkal*: hanya entry bila `dd_20d` > −30%, dengan ambang yang ditulis sebelum
   melihat data baru.
3. *Konfirmasi pantulan*: entry hanya setelah ada satu hari hijau (close > close kemarin) sesudah
   trigger. Ini menunda entry, jadi tidak lagi memakai informasi masa depan.

Masing-masing butuh minimal puluhan trade baru yang tercatat jujur (`exit_engine` +
`skipped_signals`) sebelum boleh dinilai, dengan ambang lulus yang ditetapkan di depan seperti R1-B/R4.

---

## 7. Cara mereproduksi

Data: query `trades` dengan `honest_method='exit_engine_v1_15m'` (kolom `ticker, strategy_label,
entry_date, honest_exit_at, honest_result, honest_pnl_percent_net, indicators_snapshot`), harga
`stock_prices` source `yahoo_history_incremental`, IHSG `^JKSE` via yfinance (1 Jul – 1 Des 2026).
Pengelompokan: per `entry_date`; "IHSG besok" = return close IHSG hari bursa berikutnya setelah
tanggal entry; "rata-rata trade lain" = rata-rata `honest_pnl_percent_net` trade lain dengan
`entry_date` sama (tidak termasuk trade itu sendiri).

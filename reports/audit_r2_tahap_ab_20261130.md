# Laporan Audit — R2 Tahap A (Perbaikan Mesin Exit) & Tahap B (P&L Jujur)

> **Tanggal**: 30 November 2026
> **Auditor**: sesi Claude utama (bukan sesi yang mengerjakan)
> **Yang diaudit**: commit `c949eca` (Tahap A) dan `ff90e48` (Tahap B) terhadap plan
> `docs/research/R2_PLAN_perbaikan_exit_restatement_r1b.md`
> **Sifat audit**: read-only. Tidak ada kode atau data yang diubah oleh audit ini.

---

## 1. Inti untuk dibaca dulu

1. **Tahap A (perbaikan mesin exit) dikerjakan dengan benar.** Mesin exit baru sekarang
   mengikuti urutan waktu dan berhenti di kejadian pertama. Harga keluarnya harga bar
   asli, termasuk saat gap-down. Fallback PHP yang dulu bisa menutup semua posisi satu saham
   sudah dihapus. Sinyal yang dilewati sekarang dicatat ke tabel `skipped_signals`.
2. **Tahap B (P&L jujur) angkanya benar.** Saya hitung ulang langsung dari kolom baru dan hasilnya
   sama persis dengan laporan mereka. Data lama tidak ditimpa, dan trade riil serta backtest
   tidak disentuh.
3. **Hasil akhirnya: GABUNGAN rugi setelah biaya.** Dari 207 trade forward yang bisa dihitung
   jujur, rata-ratanya **−0,74% per trade** (kotor +0,06%), dengan win rate 39% dan profit factor 0,67.
   Ini **lebih buruk** dari angka audit saya sebelumnya (−0,31%), karena audit saya ikut
   menghitung 3 trade ENRG yang skala harganya salah (lihat §4.3).
4. **Hanya Momentum yang positif** (+2,52% per trade setelah biaya). Tapi sampelnya cuma 14
   trade, dari 2 saham (BUMI & DSSA), dalam 6 minggu saat tren naik. **Belum bisa dijadikan
   pegangan** (lihat §5).
5. **Ada 3 masalah tampilan di /trades/laporan yang harus dibereskan** (lihat §6). Yang paling
   penting: kartu **"Total Equity Rp201.788.511 (+1.917,89%)"** masih tampil besar dan hijau
   di bagian atas, padahal itu angka lama yang menggelembung.
6. **Rekomendasi tetap: challenge modal riil Rp18 juta ditunda.**

---

## 2. Apa yang dikerjakan sesi sebelah

| Tahap | Commit | Isi |
|---|---|---|
| A | `c949eca` | `exit_engine.py` baru (satu sumber aturan exit), `check_trailing_stop.py` memakai mesin itu + mode `--dry-run`, fallback PHP dihapus, tabel & model `skipped_signals`, command `signals:backfill-skipped`, test Python 13 & PHP baru |
| B | `ff90e48` | 9 kolom `honest_*` di `trades`, command `trades:restate-honest-pnl`, skrip `restate_honest_pnl.py` (memakai `exit_engine` yang sama), tabel "Tercatat vs Jujur" di /trades/laporan, panel jujur di detail trade, laporan `reports/restatement_forward_pnl_20261201.md` |

---

## 3. Audit Tahap A — mesin exit

| Yang dicek | Cara | Hasil |
|---|---|---|
| Satu jalan kronologis, berhenti di trigger pertama | Baca `exit_engine.py::evaluate_exit` | **Benar.** Tidak ada lagi pemilihan "puncak tertinggi" |
| Stop loss dicek sebelum trailing stop di setiap bar | Baca kode | **Benar.** Urutannya: SL, lalu perbarui puncak, lalu TS |
| Harga keluar = harga bar asli | Baca kode | **Benar.** `exit_price = Close` bar; kalau gap-down di bar pertama hari itu, pakai `min(Open, Close)` |
| Konstanta strategi tidak diubah | Baca kode | **Benar.** SL −3,5% (BOTTOM_TO_TOP −3%), aktivasi +2%, pullback 2% (BOTTOM_TO_TOP 2,5% setelah +3%) |
| Skrip live memakai mesin baru | `grep` `check_trailing_stop.py` | **Benar.** `best_trig`/`r_peak` sudah tidak ada; `SYNC_ALERT_CLOSE` mengirim harga keluar riil |
| Fallback PHP "tutup semua posisi ticker" dihapus | Baca `CheckTrailingStopAlertCommand.php` | **Benar.** Kalau tidak ada trade yang cocok, sekarang cuma `warn` lalu dilewati |
| Mode dry-run tidak mengirim Telegram | Baca kode | **Benar.** `_send_alert(..., dry_run)` dan flag posisi tidak diubah saat dry-run |
| Kasus BRPT #759 | Kolom `honest_*` + fixture test | **Benar.** Keluar di bar 09:00 tanggal 20 Okt @1.185 (−0,84%) |

**Catatan kecil BRPT #759.** Di audit sebelumnya saya menulis posisi ini keluar di bar 09:15 @1.180.
Mesin baru keluar satu bar lebih awal, di bar 09:00 @1.185. Itu juga benar: dalam satu bar,
harga tertinggi (1.225) pasti terjadi sebelum harga penutupan bar (1.185), jadi trailing stop
memang sudah kena di bar itu. Selisihnya cuma Rp5.

**Sinyal dilewati.** Backfill mencatat 83 sinyal: GABUNGAN 69, Momentum 10, Bottom-Rebound 2,
Bottom-to-Top 2. Semua berlabel `reason='other'`, karena alasan historisnya memang tidak bisa
dipastikan lagi. Sinyal baru akan tercatat dengan alasan yang tepat.

---

## 4. Audit Tahap B — angka P&L jujur

### 4.1 Integritas data

| Yang dicek | Hasil |
|---|---|
| Kolom lama tidak ditimpa | **Benar.** Contoh #759 tetap `exit_price 1479,80`, `pnl_percent +23,83` |
| Trade riil (`is_real=1`) tidak disentuh | **Benar.** 6 trade, `honest_method` NULL |
| Backtest (`SIMULASI`) tidak disentuh | **Benar.** 370 trade, `honest_method` NULL |
| Cakupan | 263 trade forward: 248 dihitung, 12 tanpa data 15m (sebelum 26 Agu), 3 dikeluarkan (ENRG) |

### 4.2 Angka dihitung ulang langsung dari database

| Strategi | n | Tercatat (lama) | Jujur kotor | **Jujur setelah biaya** | WR | PF |
|---|---:|---:|---:|---:|---:|---:|
| GABUNGAN | 207 | +2,46% | +0,06% | **−0,74%** | 39,1% | 0,67 |
| Momentum | 14 | +5,61% | +3,32% | **+2,52%** | 85,7% | 23,05 |
| Bottom-Rebound | 17 | +0,76% | −0,35% | **−1,15%** | 41,2% | 0,47 |
| Bottom-to-Top | 10 | +0,72% | −0,89% | **−1,69%** | 20,0% | 0,26 |
| **Semua** | 248 | +2,45% | +0,17% | **−0,63%** | 41,1% | 0,71 |

**Sama persis** dengan laporan sesi sebelah.

### 4.3 Tiga trade ENRG (#736, #737, #738) — dikeluarkan dengan benar

Harga entry ketiganya (Rp978–1.041) memakai **skala harga yang sudah disesuaikan aksi korporasi**,
sedangkan bar 15 menitnya masih **skala mentah** (Rp1.340–1.445). Kalau dibandingkan langsung,
muncul profit palsu sekitar +35% per trade. Mengeluarkan ketiganya (`price_scale_mismatch`,
angka dibiarkan NULL) adalah keputusan yang benar.

Ada dua akibatnya:
- **Audit saya sebelumnya ikut salah.** Replay saya memasukkan ketiga trade ini, jadi angka
  GABUNGAN "+0,49% kotor / −0,31% setelah biaya" terlalu tinggi. Angka yang benar adalah
  **+0,06% / −0,74%**.
- **Perlu dicek lebih lanjut: apakah sinyal ENRG 29–30 Sep itu sendiri asli?** Di
  `stock_prices`, harga ENRG lompat dari 1.325 (29 Sep) ke 996,88 (30 Sep). Itu kelihatan seperti
  "turun 25%" padahal hanya pergantian skala harga. Bisa jadi trigger `ret_2d ≤ −5%`-nya muncul
  karena data, bukan karena harga benar-benar jatuh.

Selain ENRG, saya tidak menemukan trade lain yang harga entry-nya beda lebih dari 15% dari harga
bar 15 menit di hari entry.

---

## 5. Soal Momentum yang kelihatan bagus

Momentum satu-satunya strategi yang positif setelah dihitung jujur (+2,52% per trade). Tapi:
- **Cuma 14 trade** yang bisa dihitung. 9 trade lainnya terjadi sebelum ada data 15 menit.
- **Cuma 2 saham** (BUMI 8 trade, DSSA 6 trade), dalam rentang **26 Agu – 7 Okt 2026**.
- Waktu itu BUMI dan DSSA sedang naik kencang (BUMI dari Rp184 ke Rp222). Entry-nya beruntun di
  saham yang sama, jadi sebenarnya ini kira-kira **2 kejadian**, bukan 14.
- Sejak 12 Okt praktis tidak ada sinyal lagi (lihat R4 di saran riset).

Kesimpulan: **menarik untuk diteliti** (uji di data 2021–2025, seperti R4), tapi **belum bisa
dipakai untuk uang riil**.

---

## 6. Masalah tampilan /trades/laporan (perlu diperbaiki)

Dicek langsung di browser (login akun utama, `http://localhost:8012/trades/laporan`).

| # | Masalah | Dampak | Saran perbaikan |
|---|---|---|---|
| 1 | Kartu **"Total Equity (GABUNGAN resmi) Rp201.788.511 (+1.917,89%)"** masih memakai angka lama (backtest + forward yang menggelembung) dan tampil besar warna hijau | Angka paling mencolok di halaman justru yang paling menyesatkan | Untuk forward, pakai ekuitas jujur. Kalau tidak, beri label jelas "angka lama, termasuk backtest", warna netral, dan tampilkan angka jujur di sebelahnya |
| 2 | **Halaman melebar ke samping** (lebar konten 1.351 px di jendela 898 px), tabel audit "Jujur" terpotong di kanan | Kolom jujur, yang paling penting, tidak kelihatan tanpa scroll ke samping | Di `resources/views/trades/laporan.blade.php` baris 51, tag `<code>` **tidak ditutup** (`</code>` hilang) dan path panjangnya tidak bisa patah baris. Tutup tag-nya, tambahkan `break-all`, dan beri `min-w-0` pada pembungkus flex |
| 3 | Statistik lama masih bercampur dengan angka jujur: "Realized Gain +Rp259,8 jt / Realized Loss −Rp68 jt", "≈55 episode independen (85,5% WR)", "Avg R:R 1:0,79" | Pembaca bisa bingung angka mana yang benar | Beri label "lama" atau ganti ke versi jujur, konsisten dengan kartu Win Rate/PF yang sudah benar |

Yang sudah benar di tampilan: banner peringatan, kartu Win Rate / Total PnL / Expectancy / PF
versi jujur (dengan "angka lama" kecil di bawahnya), bagian "Sinyal Dilewati", dan panel jujur di
halaman detail trade.

---

## 7. Test

Dijalankan ulang oleh auditor: Python 13/13 lulus, PHP 623/623 lulus (rincian di §9).

---

## 8. Kesimpulan & langkah berikutnya

| Hal | Status |
|---|---|
| Bug lookahead mesin exit | **Sudah diperbaiki** dan terverifikasi |
| Angka P&L forward jujur | **Tersedia & benar**: GABUNGAN −0,74% per trade setelah biaya |
| Tampilan laporan | **Perlu perbaikan kecil** (3 masalah di §6) |
| Challenge Rp18 jt | **Tetap ditunda**, belum ada strategi yang terbukti untung setelah biaya |
| Tahap C (R1 amandemen, uji 2021–2025) | **Belum dikerjakan.** Masih relevan: menjawab apakah GABUNGAN memang tidak punya edge, atau periode Agu–Nov 2026 saja yang buruk |

Urutan yang disarankan:
1. Perbaiki 3 masalah tampilan di §6 (kecil).
2. Cek apakah sinyal ENRG 29–30 Sep asli atau artefak data (kecil).
3. Jalankan Tahap C (R1 amandemen). Kalau GABUNGAN juga gagal di 2021–2025, strategi ini
   dihentikan sebagai kandidat uang riil, dan riset pindah ke Momentum (R4) dengan uji jujur
   yang sama.

---

## 9. Hasil test (dijalankan ulang oleh auditor)

- Python: `python3 -m pytest quant/drawdown_bounce_tracker/ -q` → **13 passed**.
- PHP: `php artisan test` → **623 passed (2.670 assertions)**, 180 detik.

Sama dengan klaim sesi sebelah.

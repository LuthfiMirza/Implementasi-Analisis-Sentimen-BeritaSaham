# Laporan Audit — Hasil Riset R1 & Kejujuran Angka Forward GABUNGAN

> **Tanggal**: 30 November 2026
> **Auditor**: sesi Claude utama (bukan sesi yang mengerjakan R1)
> **Yang diaudit**: commit `6c57f50` (eksekusi R1 oleh sesi terpisah) + data `trades`,
> `intraday_prices`, dan `quant/drawdown_bounce_tracker/tracker.sqlite3`
> **Sifat audit**: read-only. Tidak ada kode live, tabel, atau trade yang diubah.

---

## 1. Inti untuk dibaca dulu

1. **Hasil R1 benar.** Semua klaim pentingnya saya cek ulang sendiri ke database dan hasilnya
   cocok. Ada satu salah tulis kecil (lihat §4.2) yang tidak mengubah kesimpulan.
2. **Angka profit GABUNGAN di halaman /trades tidak bisa dipercaya.** Mesin penutup posisi
   (`check_trailing_stop.py`) memakai harga dari masa depan untuk posisi yang telat masuk
   database, dan mencatat harga keluar "ideal" yang tidak pernah benar-benar terjadi di pasar.
3. **Dihitung jujur, trade GABUNGAN yang tercatat rugi tipis setelah biaya**: sekitar
   **−0,3% per trade** pada Agu–Nov 2026. Bukan +2,4% seperti yang tertulis di database.
4. **Selain itu, 69 sinyal detektor sengaja tidak dibuka** (sebagian besar karena sudah ada 3
   posisi terbuka di saham yang sama). Sinyal-sinyal itu ternyata yang paling rugi (rata-rata
   −2,29%, cuma 28% yang untung). Batas posisi per saham itu justru menolong — tapi kalau
   "ambil semua sinyal", hasilnya **−1,0% per trade setelah biaya**.
5. **Rekomendasi: Challenge modal riil Rp18 juta (rencana 1 Des 2026) DITUNDA.** Uang riil jangan
   dipakai untuk strategi yang, dihitung jujur, belum terbukti untung setelah biaya.
6. **Trade riil kamu (6 trade, +Rp5,67 juta) tidak terdampak**, karena harganya dari transaksi
   sungguhan.

---

## 2. Apa yang sudah dikerjakan sejauh ini (kronologi 30 Nov 2026)

| # | Pekerjaan | Hasil | Commit |
|---|---|---|---|
| 1 | Audit pertumbuhan modal dari data `trades` | 642 trade terpisah jadi 3 jenis: backtest (370), sinyal paper (263), riil (6). Riil: +Rp5,67 jt | — |
| 2 | Kolom `is_real` untuk memisahkan trade riil dari paper | Migrasi + backfill 6 trade riil, kartu "Transaksi Riil", tombol Tandai Riil, checkbox di form | `d9d0d60` |
| 3 | Perbaiki error `newsRefresh is not defined` di dashboard | Script dipindah ke dalam layout | `25a90a4` |
| 4 | Perbaiki MySQL yang mati sendiri setelah auto-start | `AbandonProcessGroup` di LaunchAgent | (di luar repo) |
| 5 | Update CLAUDE.md soal MySQL auto-start | — | `2b1accf` |
| 6 | Perbaiki HealthCheckTest & `/health` | Scheduler dideteksi lewat heartbeat `schedule:run` | `19c096c` |
| 7 | Plan riset R1 (uji GABUNGAN 2021–2025) | Ambang lulus dikunci di depan | `32170ee` |
| 8 | **Eksekusi R1 (sesi terpisah)** | Berhenti di tahap kalibrasi; menemukan bug mesin exit | `6c57f50` |
| 9 | **Audit R1 (laporan ini)** | Klaim R1 terverifikasi + temuan sinyal hilang | (commit laporan ini) |

---

## 3. Apa yang dilakukan R1, bahasa sederhananya

R1 bertugas menguji: *"kalau aturan GABUNGAN dijalankan di data 2021–2025 dengan akun Rp18 juta
dan biaya riil, apakah masih untung?"*

Sebelum boleh menguji tahun-tahun lama, plan mewajibkan **kalibrasi**: simulator R1 harus bisa
meniru hasil trade forward Agu–Nov 2026 yang sudah tercatat. Kalau tidak bisa meniru, simulatornya
tidak bisa dipercaya untuk tahun lain.

Hasil kalibrasi:

| Yang dicek | Syarat | Hasil | Arti |
|---|---|---|---|
| Sinyal di database ditemukan simulator | ≥85% | 99,1% | Aturan masuk (entry) ditiru dengan tepat |
| Harga beli cocok | selisih ≤1% | 0,0% | Persis sama |
| Sinyal simulator ada di database | ≥85% | 75,7% | **Gagal** — ternyata database yang kehilangan sinyal (lihat §5) |
| Hasil per trade mirip (korelasi) | ≥0,70 | 0,64 | **Gagal** |
| Arah untung/rugi sama | ≥80% | 72% | **Gagal** |

Simulator R1 bilang rata-rata **−0,6% per trade**, database bilang **+2,4%**. Sesi R1 tidak
langsung menyalahkan simulatornya — ia mengecek ulang 208 trade pakai bar 15 menit asli, dan
menemukan bahwa **yang salah adalah angka di database**. Sesuai aturan plan, R1 berhenti di sini
dan tidak lanjut ke 2021–2025. **Itu keputusan yang benar.**

---

## 4. Hasil audit atas pekerjaan R1

### 4.1 Klaim yang saya cek ulang sendiri

| Klaim R1 | Cara saya cek | Hasil |
|---|---|---|
| Bug di `check_trailing_stop.py` memilih puncak tertinggi, bukan kejadian pertama | Baca kode baris 147–175 | **Benar.** `if best_trig is None or r_peak > best_trig["peak"]` memilih trailing stop dengan puncak tertinggi dari SEMUA bar; stop loss baru dicek kalau trailing stop tidak ada sama sekali |
| 135 dari 214 trade dicatat ≥1 hari setelah tanggal beli (87 trade ≥2 hari) | Query `DATEDIFF(created_at, entry_date)` | **Benar** (135 dan 87) |
| 56 dari 81 stop loss tercatat persis −3,50%, terburuk −3,68% | Query `trades` | **Benar** |
| BUMI/DEWA/INET gap-down 20 Okt (125→117, 242→226, 174→162) | Bar 15m pukul 09:00 | **Benar** |
| PTRO #865 & RAJA #871 dicatat untung besar padahal sudah kena stop loss | Query `trades` | **Benar** (dibuat 10 Nov, entry 6 Nov, tercatat +23,84% & +13,50%) |
| Angka jujur jauh di bawah angka database | Replay independen 214 trade di bar 15m (kode saya sendiri, bukan kode R1) | **Benar.** DB +2,44% → jujur +0,53% kotor → **−0,27% setelah biaya** (R1: +0,28% / −0,52%; beda tipis karena detail aturan, kesimpulan sama) |
| 67 sinyal ada di detektor tapi tidak ada di `trades` | Bandingkan `tracker.sqlite3` vs MySQL | **Benar** (saya dapat 69; beda cara mencocokkan) |
| Read-only: tidak ada data live yang diubah | `git show --stat`, jumlah `trades`=642, `is_real`=6 | **Benar.** Commit hanya berisi file baru + `plan.md` |
| Unit test simulator | `pytest quant/research_r1/test_rules.py` | **7/7 lulus** |

**Contoh paling jelas (BRPT #759):** beli Rp1.195 tanggal 19 Okt. Database mencatat keluar
Rp1.479,80 tanggal 27 Okt = **+23,83%**. Di bar 15 menit asli, tanggal 20 Okt pukul 09:00 harga
naik ke 1.225 (trailing stop aktif), lalu bar 09:15 ditutup di 1.180. Menurut aturan sistem itu
sendiri, posisi ini **keluar di 1.180 (−1,3%)** pagi itu. Angka 1.479,80 = 98% × puncak 1.510 yang
baru terjadi 21 Okt — tidak mungkin diketahui pada 20 Okt pagi.

### 4.2 Kesalahan di laporan R1 (kecil, tidak mengubah kesimpulan)

- **BRPT ikut disebut "gap-down −6,4%" pada 20 Okt.** Faktanya BRPT dibuka datar di 1.195 (sama
  dengan harga beli). Yang gap-down hanya BUMI, DEWA, INET. BRPT tetap salah tercatat, tapi
  karena trailing stop yang memakai puncak masa depan, bukan karena gap-down.

### 4.3 Kekurangan di plan R1 yang saya tulis sendiri

- Plan R1 §5.4 menyuruh simulator harian menganggap stop loss kena kalau **harga terendah hari
  itu** (`low`) ≤ −3,5%. Padahal sistem live memakai **harga penutupan bar 15 menit**. Aturan
  `low` lebih keras (simulator: 130 stop loss vs 75 di replay 15m), jadi ikut memperbesar selisih
  kalibrasi. Ini kesalahan plan saya, bukan kesalahan eksekutor. Sudah diperbaiki di amandemen
  (lihat plan R2, Tahap C).
- Plan R1 memakai angka database sebagai "kebenaran" kalibrasi. Ternyata angka database sendiri
  yang rusak. Amandemen menggantinya dengan replay 15 menit yang jujur.

---

## 5. Temuan baru dari audit: sinyal yang dilewati

Detektor (`detect_signal.py`) mencatat setiap sinyal ke `tracker.sqlite3`. Dari Agu–Nov 2026 ada
**283 sinyal**, tapi hanya **214 yang menjadi trade** di MySQL. **69 sinyal hilang**, paling
banyak di hari-hari crash Oktober (14 Okt: 8, 16 Okt: 6, 22–23 Okt: 10, 27 Okt: 5).

Saya hitung jujur (bar 15m, urutan waktu, aturan sistem sendiri) semua sinyal itu:

| Kelompok | Jumlah | Rata-rata kotor | Setelah biaya 0,8% | Yang untung |
|---|---:|---:|---:|---:|
| Masuk ke `trades` | 214 | +0,49% | −0,31% | 46% |
| **Dilewati, tidak ada di `trades`** | **69** | **−2,29%** | **−3,09%** | **28%** |
| **Semua sinyal detektor** | **283** | **−0,19%** | **−0,99%** | **41%** |

**Kenapa hilang? Sebagian besar disengaja.** `DetectDrawdownBounceSignalCommand::syncPositionToJournal`
(baris ~136–224) sengaja tidak membuka trade kalau:
1. sudah ada **3 posisi terbuka** di saham & strategi yang sama (`MAX_CONCURRENT_POSITIONS_PER_TICKER_STRATEGY = 3`),
2. saham masuk **blacklist** (PF < 1,0),
3. sinyal dapat **Grade C** (aturan FF-1, baru aktif sejak 26 Nov 2026, commit `71480c6`),
4. saham tidak ada di tabel `stocks`.

Saat crash Oktober, leg drawdown menyala berhari-hari untuk saham yang sama, sehingga batas 3
posisi itu yang paling banyak memotong sinyal. Hasilnya jelas: **menambah posisi di saham yang
sedang terus jatuh itu rugi**, dan batas posisi itu menolong.

Yang tetap jadi masalah: sinyal yang dilewati **tidak dicatat di MySQL sama sekali** (hanya di
`tracker.sqlite3` dan log). Jadi siapa pun yang membaca /trades tidak tahu ada 69 sinyal yang
dilewati beserta hasilnya. Plan R2 Tahap A menambahkan pencatatan "sinyal dilewati + alasannya".

Jadi ada dua cara membaca angkanya:
- **Aturan seperti yang benar-benar dijalankan** (dengan batas posisi): **−0,31% per trade setelah
  biaya** (214 trade). Inilah angka yang relevan untuk akun.
- **Ambil semua sinyal**: **−0,99% per trade setelah biaya** (283 sinyal).

Dua-duanya negatif setelah biaya. Kesimpulan tidak berubah.

---

## 6. Angka jujur vs angka lama

| Ukuran | Angka di database / laporan lama | Angka jujur (audit ini) |
|---|---|---|
| Rata-rata per trade GABUNGAN forward | +2,44% (tanpa biaya) | +0,49% kotor, **−0,31% setelah biaya** (trade tercatat) |
| Kalau semua sinyal diambil (termasuk 69 yang dilewati) | tidak dihitung | **−0,99% setelah biaya** |
| Win rate | ~56–60% | **41–46%** |
| Stop loss | selalu ~−3,5% | sering lebih dalam karena gap-down (sampai −6,9%) |
| Profit factor (yang sempat saya laporkan) | ~3,8 | tidak valid — dihitung dari angka yang menggelembung |
| Simulasi akun Rp18 jt "+40,5% dalam 3,6 bulan" (dari analisis lain) | — | tidak valid — memakai angka database yang sama |

**Pengakuan:** analisis saya sebelumnya di sesi ini (PF ~3,8, "+Rp63,5 jt paper", rekomendasi
GABUNGAN sebagai kandidat utama) ikut memakai angka database yang menggelembung. Saat itu saya
belum mengecek cara harga keluar dicatat. Laporan ini menggantikan angka-angka tersebut.

Strategi lain (MOMENTUM, BOTTOM_REBOUND, BOTTOM_TO_TOP) memakai mesin exit yang sama, jadi angka
mereka **kemungkinan besar juga menggelembung**. Belum dihitung ulang — masuk plan R2 Tahap B.

---

## 7. Apa artinya buat rencana kamu

- **Challenge Rp18 juta: tunda.** Bukan dibatalkan selamanya — ditunda sampai ada strategi yang,
  dihitung jujur dan setelah biaya, terbukti untung.
- **Jangan ambil keputusan beli dari angka di /trades/laporan** sampai Tahap B (hitung ulang)
  selesai. Halaman itu masih menampilkan angka lama.
- **Sistem sinyal boleh tetap jalan sebagai paper**, tapi angkanya baru bisa dipercaya setelah
  Tahap A (perbaikan mesin exit + sinyal hilang) selesai.
- **Untuk skripsi**, temuan ini justru berharga: contoh nyata bagaimana *lookahead bias* dan
  *survivorship* di pencatatan forward bisa mengubah strategi yang kelihatan untung menjadi rugi.
  Data asli tetap disimpan apa adanya sebagai bukti.

---

## 8. Langkah berikutnya

Plan eksekusi lengkap untuk sesi terpisah:
[`docs/research/R2_PLAN_perbaikan_exit_restatement_r1b.md`](../docs/research/R2_PLAN_perbaikan_exit_restatement_r1b.md)

| Tahap | Isi | Mengubah kode live? |
|---|---|---|
| **A** | Perbaiki mesin exit (kejadian pertama, SL & TS berurutan, harga keluar asli) + catat sinyal yang dilewati beserta alasannya | **Ya** (disetujui user 30 Nov) |
| **B** | Hitung ulang semua trade forward ke kolom "P&L jujur" terpisah; data lama tidak ditimpa; /trades/laporan menampilkan keduanya | Ya (kolom & tampilan baru) |
| **C** | R1 dengan amandemen: kalibrasi ke replay 15m jujur, lalu uji 2021–2025 | Tidak (riset saja) |

---

## 9. Cara memeriksa ulang angka di laporan ini

```bash
cd "/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app"
# Bug di kode:
sed -n 140,195p quant/drawdown_bounce_tracker/check_trailing_stop.py
# Trade telat & stop loss persis -3,5%:
/Applications/XAMPP/xamppfiles/bin/mysql -uroot -h127.0.0.1 sentimena_dashboard -e "
  SELECT SUM(DATEDIFF(created_at,entry_date)>=1) telat, COUNT(*) n
  FROM trades WHERE strategy_label='gabungan' AND status='closed' AND notes NOT LIKE 'SIMULASI%';"
# Hasil R1 & unit test:
python3 -m pytest quant/research_r1/test_rules.py -q
cat output/research_r1/calibration_summary.json
```
Replay 15m independen di audit ini dilakukan dengan skrip sementara (aturan: bar 15m sesudah hari
entry, maks 10 hari bursa; keluar di close bar pertama yang ≤ entry×0,965, atau close bar pertama
yang ≤ puncak×0,98 setelah puncak ≥ entry×1,02; selain itu close bar terakhir). Tahap B di plan R2
akan menjadikannya kode permanen yang teruji.

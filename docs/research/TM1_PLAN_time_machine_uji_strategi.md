# TM1 — Time Machine: Uji 12 Strategi + Profil Risiko, lalu Halaman "Rencana Trade" — Plan Eksekusi

> **Status**: T0–T7 SELESAI (3 Des 2026). Laporan: `reports/research_tm1_time_machine_20261203.md`. T8 selesai (lihat `TM2_PLAN_halaman_rencana_trade.md`).
> **Sifat**: riset **read-only** (Tahap T0–T7). Tidak ada perubahan kode live, database, scheduler,
> Telegram, atau trade. Produk (halaman web) baru dikerjakan di Tahap T8 **setelah** laporan TM1
> dibaca user dan disetujui.
> **Wajib baca dulu**: `CLAUDE.md`; `plan.md` (Fase R1-B, R4, R5, R6, R7, IL1–IL3, PA1–PA6, DD1, PC1,
> FNB1); `docs/research/R1_PLAN_gabungan_oos_2021_2025.md` (metode exit harian `D-close`);
> `docs/research/FORWARD_PATTERNS_PROTOCOL.md`; `docs/research/FORWARD_BASKET_PROTOCOL.md`.
> Perubahan plan ini **hanya** lewat bagian "Amandemen" bertanggal di akhir file.

---

## 0. Kenapa riset ini ada (konteks singkat)

**Pertanyaan user (1–3 Des 2026), dirangkum:**
1. "Gimana caranya biar untung, bisa tahan beberapa hari, bukan keluar-masuk tiap hari?"
2. Repo `github.com/jakeschincariol/day-trader-skill` punya **Time Machine**: sebelum beli, rencana
   (harga beli, stop, target) diputar ulang 10.000 kali dari data saham itu sendiri, plus dicek di
   setiap hari lalu yang setupnya sama, lalu diberi vonis jujur. User tertarik fitur ini.
3. "Strategi yang sudah ada di kita + strategi dari skill itu, bisa diuji sekalian pakai time machine?"

**Yang sudah kita tahu (jangan diulang tanpa alasan):** belum ada satu strategi pun yang lolos uji
jujur untuk uang riil. Satu-satunya keunggulan yang terbukti adalah keranjang momentum R6 + filter
tren IHSG, tapi turunnya bisa sampai −54%. Lihat §2.

**Apa yang TM1 jawab:**
- **A (riset):** Dari 12 strategi (7 milik kita + 5 pola harian dari skill), mana yang punya keunggulan
  nyata di IDX setelah biaya, dan seberapa dalam serta seberapa lama ruginya bisa terjadi?
- **B (alat):** Apakah "peluang" yang dikeluarkan time machine (kena target / kena stop) **cocok dengan
  kenyataan**? Kalau tidak cocok, alatnya menyesatkan dan tidak boleh dibuat jadi halaman.
- **C (produk, T8):** Kalau B lolos, bangun halaman **Rencana Trade** di web (§8).

**Yang TM1 tidak jawab:** strategi intraday (Self Radar V1, BSJP, opening range breakout) karena data
intraday baru ~3 bulan; tanda Beli manual (keputusan dari mata, tidak bisa diputar ulang).

---

## 1. Hasil akhir yang diharapkan

| No | Hasil | Lokasi |
|---|---|---|
| 1 | Kode riset + test | `quant/research_tm1/` |
| 2 | Output angka (CSV/JSON/PNG) | `output/research_tm1/` |
| 3 | Laporan awam + teknis | `reports/research_tm1_time_machine_<YYYYMMDD>.md` |
| 4 | Entri `plan.md` "Fase TM1" (10–20 baris) | `plan.md` |
| 5 | Memori proyek diperbarui | memori `intraday-lowhigh-research` / file baru `tm1-time-machine` |
| 6 | (T8, setelah disetujui) plan produk `TM2_PLAN_halaman_rencana_trade.md` | `docs/research/` |

---

## 2. Riwayat riset yang relevan (peta supaya tidak mengulang)

| Fase | Yang diuji | Vonis | Pelajaran untuk TM1 |
|---|---|---|---|
| R1-B | GABUNGAN 2021–2025, akun Rp18 jt | TIDAK LAYAK (PF 0,74) | Metode exit harian `D-close` sudah dikalibrasi ke mesin 15m |
| R4 | Momentum RSI>60, 4 saham | TIDAK LAYAK (PF 2021–23 1,27) | Periode pemilihan (2024+) ≠ bukti |
| R5 | Tren IHSG & tren saham | Filter MA50>MA200 IHSG terbukti sebagai rem | Filter pasar dicatat sebagai info |
| R6 | Keranjang 10 saham momentum + filter | Keunggulan terbukti, DD −54% → tidak layak | Diukur sebagai portofolio, bukan per trade |
| R7 | Rem risiko keranjang | TIDAK LAYAK | Rem menurunkan untung ≈ IHSG |
| IL1 | Pola low/high intraday | Tidak ada pola layak | Uji cluster per tanggal wajib (gap-down palsu) |
| IL2 | Jebol lalu reclaim MA20 + volume | TIDAK LAYAK (PF 0,69) | Volume besar ≠ pembeli kuat |
| IL3 | ORB dari skill di IDX 5m | Negatif bahkan sebelum biaya | Skill = disiplin, bukan sinyal |
| PA1/PA2 | Label pola & bentuk chart | Tidak unggul vs acak | Bull flag versi chart sudah gagal |
| PA5/PA6 | Gabungan pemicu + volume + MA20 + IHSG | Tidak lulus | — |
| DD1/PC1 | Pantulan setelah jatuh dalam | Tidak terbukti | Oversold bounce perlu bukti baru |
| FNB1 | Net buy asing | Gagal | — |
| Pola A/B | Jenuh jual / hijau kuat | Sedang uji maju (sejak 1 Des) | Uji maju = penentu, TM1 tidak boleh mengubahnya |
| Tanda manual | Trailing 5%→2,5% dikunci | Sedang uji maju (sejak 2 Des) | Di luar TM1 |

---

## 3. Inventaris data (dicek 3 Des 2026)

| Data | Lokasi | Rentang | Dipakai untuk |
|---|---|---|---|
| Harga harian 130 saham | MySQL `stock_prices` `source='yahoo_history_incremental'` + `quant/research_r1/price_adjustments.json` via `quant/research_r1/load_data.py` | 2021-09-02 → 2026-12-03 | Semua uji utama |
| IHSG harian | `load_data.load_ihsg()` | 2001 → sekarang | Filter tren (info) & pembanding |
| Bar 15m | `intraday_prices` `interval='15m'` | 26 Agu 2026 → sekarang | Cek kecocokan exit harian vs 15m (T2) |
| Bar 5m | `intraday_prices` `interval='5m'` | 9 Sep 2026 → sekarang | Tidak dipakai (terlalu pendek) |
| Hasil lama | `output/research_r1/`, `output/research_r5/`, log forward | — | Angka acuan reproduksi (T2) |

**Gotcha data (wajib):**
- Pakai `apply_price_adjustments(write_cache=False)`; **jangan** `apply_split_adjustments` (menulis
  cache riset R1).
- Jangan pakai baris `source='seed'` atau `source='command'`.
- `idx_daily_summaries` bernilai 0 dengan `frequency=0` = hari gagal scrape, bukan nol.
- Data dibekukan di T0: tanggal terakhir yang dipakai dicatat di amandemen dan tidak berubah sampai
  laporan selesai (data baru tidak boleh menggeser hasil di tengah jalan).

---

## 4. Daftar 12 strategi (DIKUNCI di T0)

Semua sinyal dihitung di **close hari t**, beli di **close hari t+1**. Indikator dari close mentah
yang sudah dikoreksi `price_adjustments.json`. RSI14 = Wilder. MA20 = rata-rata close 20 hari.

### 4.1 Milik kita (aturan disalin dari kode live; T0 wajib mencocokkan baris kodenya)

| No | Kode | Sinyal | Exit asli | Universe asli | Sumber aturan | Status vonis |
|---|---|---|---|---|---|---|
| S1 | GABUNGAN | `ret_2d ≤ −5%` ATAU `drawdown_20d ≤ −20%` (kaki drawdown hanya untuk `COMBINED_RULE_TICKERS`) | SL −3,5%, trailing 2% aktif setelah +2%, maks 10 hari | 11 saham `GABUNGAN_SCAN_TICKERS` | `detect_signal.py` L60–100, L694–745 | Sudah: TIDAK LAYAK (R1-B) |
| S2 | MOMENTUM | `RSI14 > 60` | Sama dengan S1 | BUMI, DEWA, BRPT, DSSA | `detect_momentum()` | Sudah: TIDAK LAYAK (R4) |
| S3 | BOTTOM_REBOUND | Close pertama kali ≥ `bottom_10d(kemarin) × 1,05` | SL −3,5%, trailing 2% setelah +2%, **tanpa** batas hari | BUMI, DEWA | `detect_bottom_rebound()` | Belum diuji di data panjang |
| S4 | TINS_BOTTOM_TO_TOP | (Stoch %K < 30 ATAU BB %B < 0,25 ATAU RSI14 < 45) DAN close > open DAN close > close kemarin | SL −3%, trailing 2% setelah +2%, jadi 2,5% setelah +3%, tanpa batas hari | TINS | `detect_tins_bottom_to_top()` + `exit_engine.py` | Sampel kecil |
| S5 | POLA_A | `RSI14 ≤ 31` DAN close ≤ 0,86 × MA20 | Tahan 20 hari, tanpa stop | likuid ≥ Rp30 M | `FORWARD_PATTERNS_PROTOCOL.md` | Uji maju berjalan |
| S6 | POLA_B | return harian ≥ +5% DAN volume relatif ≥ 1,1 DAN close ≥ MA20 | Tahan 20 hari, tanpa stop | likuid ≥ Rp30 M | `FORWARD_PATTERNS_PROTOCOL.md` | Uji maju berjalan |
| S7 | KERANJANG_R6 | 10 saham return-126 tertinggi, close > MA200, hanya saat IHSG MA50 > MA200 | Rebalance bulanan | likuid | `quant/research_r5/basket_momentum.py` | Sudah: keunggulan ada, DD terlalu dalam |

Parameter indikator S4 (periode Stochastic, Bollinger) **disalin persis** dari fungsi indikator
`detect_signal.py` di T0 dan ditulis di amandemen. Jangan menebak.

### 4.2 Dari skill day-trader (`trader-scanner/scan.py`, setup harian)

| No | Kode | Sinyal (versi skill, di close) |
|---|---|---|
| S8 | BREAKOUT_20D | close hari ini > semua close 20 hari sebelumnya |
| S9 | BULL_FLAG | naik > 10% selama 10 hari sebelum 5 hari terakhir, lalu 5 close terakhir dalam rentang 5% |
| S10 | RECLAIM_MA20 | close kemarin < MA20 kemarin DAN close hari ini > MA20 hari ini |
| S11 | OVERSOLD | RSI14 < 30 |
| S12 | OVERSOLD_BOUNCE | RSI14 kemarin < 30 DAN close hari ini > close kemarin |

- T0 wajib membaca fungsi setup di `scan.py` (unduh ke folder kosong, baca saja, jangan dijalankan)
  dan mencatat indeks hari persisnya di amandemen, terutama S9.
- Syarat harga ≥ $5 dan volume ≥ 1 juta lembar milik skill **diganti** filter likuiditas IDX (§5).
- Skill tidak punya aturan jual untuk setup harian. Exit utama S8–S12 = **tahan 10 hari bursa**
  (H10). H5 dan H20 hanya informasi.
- Lisensi repo MIT: ide boleh diadaptasi. Kalau ada kode yang disalin, sertakan pemberitahuan lisensi.

### 4.3 Dua versi universe untuk S1–S4

- **U-ASAL**: saham asli strategi itu (hasil di saham asalnya cenderung terlalu bagus, karena aturan
  lahir dari saham tersebut).
- **U-LUAS**: semua saham likuid (§5). Ini bukti utama untuk S1–S4 dan S8–S12.

---

## 5. Mesin uji (DIKUNCI di T0)

| Item | Aturan |
|---|---|
| Likuiditas | rata-rata nilai transaksi 20 hari **sebelum** hari sinyal ≥ Rp30 miliar (point-in-time) |
| Entry | close hari t+1 |
| Exit S1–S4 | Metode harian `D-close` R1-B: SL dicek pada close; trailing aktif saat puncak close ≥ entry × 1,02; keluar di close saat close ≤ puncak × (1 − pullback); batas hari sesuai §4.1. **Wajib memakai ulang** `quant/research_r1/rules.py` bila fungsinya sudah ada, bukan menulis ulang |
| Exit S5, S6 | close hari bursa ke-20 setelah entry |
| Exit S8–S12 | close hari bursa ke-10 (utama), ke-5 dan ke-20 (info). Info tambahan: exit S1 (SL/trailing) |
| Posisi | maks 1 posisi terbuka per saham per strategi; sinyal baru saat posisi masih terbuka diabaikan |
| Biaya | 0,8% bolak-balik (sensitivitas 0,4% dan 1,2%) |
| Periode | **P1** sinyal 2021-09-02 → 2023-12-29; **P2** 2024-01-02 → tanggal beku T0. Banyak aturan kita lahir dari data 2024+, jadi **P1 adalah bukti utama** untuk S1–S6 |
| Pembanding acak | untuk tiap trade, 200 entry acak di saham dan periode yang sama, exit sama; seed `20261201` |
| Filter tren IHSG | MA50 > MA200 dicatat per sinyal sebagai **info**, tidak menyaring. Analisis "dengan vs tanpa filter" hanya informasi |

---

## 6. Syarat lulus (DIKUNCI di T0)

Dihitung per strategi, di U-LUAS, exit utama.

| Kode | Syarat |
|---|---|
| L1 | n ≥ 100 trade total dan ≥ 30 di tiap periode |
| L2 | rata-rata net > 0 di **P1 dan P2** |
| L3 | profit factor ≥ 1,3 (seluruh periode) |
| L4 | selisih vs acak > 0 dengan batas bawah **CI99** > 0 (bootstrap 10.000×), dan selisih positif di P1 dan P2. CI99 dipakai karena ada ±20 uji sekaligus |
| L5 | rata-rata masih > 0 setelah membuang 5 trade terbaik |
| L6 | rata-rata **per tanggal** (semua trade di tanggal sama dirata-ratakan dulu) > 0 |

**Vonis:** `KANDIDAT UJI MAJU` (L1–L6 lulus) / `LEMAH` (L1, L2, L3 lulus, sisanya tidak) /
`TIDAK LAYAK`.

**Aturan khusus:**
- S1, S2, S7: vonis lama **tetap berlaku**. TM1 hanya menambah profil risiko.
- S5, S6: vonis ditentukan uji maju. TM1 hanya mereproduksi angka historis dan profil risiko.
- `KANDIDAT UJI MAJU` **tidak** berarti layak uang riil; artinya boleh dibuat protokol uji maju baru.

---

## 7. Tahapan eksekusi

Setiap tahap: kerjakan checklist → jalankan test → commit dengan awalan `tm1(Tx):` → tambah 1–3 baris
di `plan.md` (Fase TM1) → isi baris di §11 "Log eksekusi" file ini → push.

### T0 — Persiapan & kunci aturan (WAJIB sebelum menjalankan uji apa pun)
- [ ] `git status -sb`; catat file dirty milik sesi lain, jangan disentuh atau di-commit.
- [ ] Cek MySQL hidup (`nc -z 127.0.0.1 3306`; kalau mati: `launchctl kickstart -k gui/$(id -u)/com.luthfimirza.mariadb.autostart`).
- [ ] Salin aturan persis S1–S4 dari `detect_signal.py` dan `exit_engine.py` (nomor baris + nilai).
- [ ] Baca setup harian `scan.py` skill; catat indeks hari S8–S12.
- [ ] Tetapkan tanggal beku data (hari bursa final terakhir).
- [ ] Tulis "Amandemen terkunci TM1 (tanggal)" di akhir file ini: semua hal di atas + perubahan apa pun
      dari §4–§6 beserta alasannya.
- [ ] Commit `tm1(T0): kunci aturan sebelum dijalankan`. **Hash ini harus lebih awal dari semua hasil.**

**Selesai bila:** amandemen ter-commit dan ter-push.

### T1 — Mesin bersama + test
- [ ] `quant/research_tm1/data.py`: muat harga (read-only), terapkan koreksi tanpa menulis cache,
      hitung indikator (RSI Wilder, MA20, return, volume relatif, nilai transaksi 20 hari sebelumnya).
- [ ] `signals.py`: 12 fungsi sinyal murni (input DataFrame, output tanggal sinyal).
- [ ] `exits.py`: tahan-N-hari dan SL/trailing harian (memanggil `research_r1/rules.py` bila ada).
- [ ] `metrics.py`: net, win rate, PF, per tanggal, tanpa 5 terbaik, acak, bootstrap.
- [ ] `test_tm1.py` minimal:
  - indikator benar di seri contoh (RSI Wilder, MA20);
  - setiap sinyal di contoh buatan (positif dan negatif);
  - tidak ada lookahead (sinyal t → entry t+1; likuiditas memakai data sebelum t);
  - biaya dipotong sekali per trade;
  - 1 posisi terbuka per saham;
  - trailing tidak aktif sebelum +2% dan tidak pernah turun;
  - seed sama → hasil acak sama.
- [ ] `python3 -m pytest quant/research_tm1/ -v` hijau.

**Selesai bila:** semua test hijau dan ter-commit.

### T2 — Kalibrasi: mesin harus mereproduksi riset lama
- [ ] S1 di U-ASAL dengan aturan R1-B → bandingkan dengan angka per-trade R1-B (611 trade U1,
      rata-rata −0,440%). Toleransi: jumlah trade ±2%, rata-rata ±0,05 pp.
- [ ] S2 di U-ASAL → bandingkan dengan R4 P-ALL (404 trade, PF 1,36). Toleransi sama.
- [ ] S5/S6 tahan 20 hari → bandingkan dengan angka protokol pola (A +1,2/+7,1/−3,5%; B +1,5/+6,1/−6,8%
      per periode lama). Toleransi ±0,3 pp (periode bisa beda tanggal akhir; catat bedanya).
- [ ] S7 → jalankan ulang `basket_momentum.py` apa adanya, cocokkan Rp18 → 39,4 jt (2021–2026).
- [ ] Cek exit harian vs 15m untuk sinyal S1–S4 sejak 26 Agu 2026 (korelasi, selisih rata-rata, arah).

**Gerbang:** kalau satu reproduksi di luar toleransi → **BERHENTI**, cari penyebab (bug mesin atau
beda data), tulis di laporan, perbaiki mesin (bukan aturan), ulangi T2. Jangan lanjut ke T3 sebelum
lolos.

### T3 — Uji 12 strategi (tabel utama)
- [ ] Jalankan S1–S6 dan S8–S12 di U-LUAS (dan S1–S4 di U-ASAL), P1, P2, gabungan.
- [ ] Hitung L1–L6 per strategi + vonis.
- [ ] Sensitivitas biaya 0,4% / 1,2%; info H5 / H20; info dengan vs tanpa filter IHSG.
- [ ] Simpan `output/research_tm1/summary.json`, `trades_<strategi>.csv`, `table_main.csv`.

**Selesai bila:** tabel 12 baris lengkap, tidak ada sel kosong tanpa penjelasan.

### T4 — Time machine A: profil risiko per strategi (urutan trade)
Untuk setiap strategi (termasuk yang gagal, supaya kelihatan seberapa sakit):
- [ ] Ambil daftar trade nyata; acak urutannya 10.000× (seed `20261201`).
- [ ] Akun Rp18 jt, tiap trade memakai 25% ekuitas, lot 100 lembar, biaya 0,8%.
- [ ] Laporkan: akhir median, P5, P95; turun terdalam median & P95; rugi beruntun terpanjang median &
      P95; peluang ekuitas pernah < 50% modal.
- [ ] S7 memakai return bulanan keranjang (bootstrap blok 3 bulan), bukan daftar trade.

### T5 — Time machine B: simulasi jalur harga untuk satu rencana
Ini mesin yang nanti dipakai halaman Rencana Trade.
- [ ] Input: saham, harga beli, stop %, target %, maksimal hari, jendela data (120/250/750 hari).
- [ ] Ambil rasio OHLC harian terhadap close kemarin dari jendela itu; susun jalur dengan blok 5 hari
      berurutan (menjaga momentum/gejolak beruntun); 10.000 jalur; seed tetap dan dicetak.
- [ ] Cek urutan dalam satu hari secara konservatif: gap di open dicek dulu, lalu stop sebelum target.
- [ ] Output: peluang kena target / kena stop / waktu habis, peluang untung setelah biaya, rata-rata net,
      persentil 5/50/95, kipas harga per hari.
- [ ] Pembanding "kejadian nyata": rencana yang sama dipasang setiap hari di jendela itu.

### T6 — Uji kejujuran time machine (GERBANG untuk produk)
Pertanyaan: kalau mesin bilang "peluang kena target 40%", apakah kenyataannya ±40%?
- [ ] Ambil sampel tetap: 20 saham likuid × tanggal tiap 10 hari bursa di P2 × 3 rencana
      (+5/−5% 5 hari, +10/−7% 10 hari, +20/−10% 20 hari). Seed `20261201`.
- [ ] Di tiap titik, jalankan T5 **hanya dengan data sebelum tanggal itu**, lalu bandingkan dengan
      yang benar-benar terjadi sesudahnya.
- [ ] Kelompokkan prediksi P(target) per 10 poin persen; hitung kenyataan per kelompok.
- [ ] **Lulus** bila selisih rata-rata |prediksi − kenyataan| ≤ 5 poin persen dan tidak ada kelompok
      (n ≥ 30) yang meleset > 10 poin. Bandingkan juga jendela 120 vs 250 vs 750 hari; pilih yang paling
      jujur **di P1** lalu cek di P2.
- [ ] Gagal → halaman Rencana Trade boleh dibuat **tanpa** angka peluang (hanya lot, risiko, kejadian
      nyata), dengan catatan alasannya.

### T7 — Laporan, pencatatan, memori
- [ ] Laporan `reports/research_tm1_time_machine_<YYYYMMDD>.md`, urutan:
  1. Jawaban awam (5–8 kalimat) untuk 3 pertanyaan user di §0.
  2. Tabel utama 12 strategi (n, net P1/P2, PF, vs acak, L1–L6, vonis).
  3. Hasil kalibrasi T2.
  4. Profil risiko T4 (tabel + grafik).
  5. Uji kejujuran T6 (grafik prediksi vs kenyataan) + jendela terpilih.
  6. Keterbatasan (§9).
  7. Rekomendasi: strategi mana boleh dibuat protokol uji maju (kalau ada) dan apakah T8 lanjut.
- [ ] `plan.md` Fase TM1 (10–20 baris; hasil gagal tetap ditulis).
- [ ] Perbarui memori proyek.
- [ ] Commit `tm1(T7): laporan` + push.

### T8 — Produk: halaman "Rencana Trade" (HANYA setelah user setuju)
Ditulis jadi plan terpisah `TM2_PLAN_halaman_rencana_trade.md`, isi minimal:
- Input: saham, harga beli, stop, target, lama tahan, modal, rugi maksimum.
- Hitung lot: `floor(rugi_maks / (risiko per lembar + biaya) / 100)` lot, cek kas dan fraksi harga.
- Tampilkan: peluang dari T5 (hanya kalau T6 lulus), kejadian nyata, profil risiko strategi bila
  rencana berasal dari sinyal, peringatan (likuiditas, filter IHSG mati, data < 250 hari, ARB/suspensi).
- Vonis tampil apa adanya: "Condong rugi" / "Hampir lempar koin" / "Condong untung (hanya bila konsisten
  di jendela 120/250/750)". Tampilkan juga jumlah variasi rencana yang sudah dicoba user hari itu.
- Simpan rencana (append-only) → dibandingkan dengan hasil sebenarnya → evaluasi kejujuran berjalan.
- Laravel service memanggil Python (pola sama dengan prediction API), test PHPUnit, `npm run build`
  bila Blade berubah, verifikasi di browser.

---

## 8. Aturan pencatatan (supaya bisa dipahami nanti)

1. **Satu sumber kebenaran:** file ini. Perubahan aturan = amandemen bertanggal di akhir file +
   jalankan ulang semua varian yang terdampak.
2. **Setiap tahap** menulis satu baris di §11 (tanggal, tahap, commit, hasil singkat).
3. **`plan.md`** mendapat entri "Fase TM1" yang diperbarui di T0, T2, T3, T6, T7.
4. **Angka gagal tetap dicatat** (bukti skripsi, bukan sampah).
5. **Commit**: stage file eksplisit (jangan `git add -A`), awalan `tm1(Tx):`, lalu push.
6. **Output besar** (CSV trade) boleh di-commit kalau < 5 MB; kalau lebih, ringkasan saja dan catat cara
   membuat ulang.
7. **Memori proyek**: diperbarui di T7 dengan vonis dan tautan ke laporan.

---

## 9. Keterbatasan yang wajib ditulis di laporan

- Universe 130 saham adalah saham yang masih ada di 2026 (survivorship); hasil cenderung terlalu bagus.
- Exit harian tidak tahu urutan dalam satu hari; SL/trailing sempit diperkirakan (`D-close`), dicek ke
  15m hanya untuk ±3 bulan terakhir.
- ARB beruntun, suspensi, dan antrean tidak dimodelkan; stop bisa tidak tereksekusi.
- S1–S6 lahir dari melihat data 2024–2026 di saham tertentu; P2 dan U-ASAL bukan bukti.
- Time machine membangun masa depan dari masa lalu; berita besar dan aksi korporasi bisa di luar
  semua jalur simulasi.
- ±20 uji sekaligus: satu-dua "lulus" bisa kebetulan, karena itu L4 memakai CI99 dan wajib uji maju.

---

## 10. Larangan

- ❌ Menambah strategi, mengubah ambang, periode, biaya, atau syarat lulus setelah melihat hasil
  (kecuali amandemen bertanggal + jalankan ulang semua).
- ❌ Memilih jendela, lama tahan, atau universe "terbaik" dari P2.
- ❌ Mengubah aturan uji maju yang sedang berjalan (Pola A/B, FWD-R6, tanda manual) karena hasil TM1.
- ❌ Mengubah kode live, DB, `routes/console.php`, Telegram, atau `/trades` selama T0–T7.
- ❌ Memakai `pnl_percent` lama, baris SIMULASI, atau Grade sebagai input.
- ❌ Menjalankan script dari repo skill; hanya dibaca.

---

## 11. Log eksekusi (diisi tiap tahap)

| Tanggal | Tahap | Commit | Hasil singkat |
|---|---|---|---|
| 2026-12-03 | Plan ditulis | `85109c8` | Belum ada uji dijalankan |
| 2026-12-03 | T0 kunci aturan | commit `tm1(T0)` | Amandemen TM1-A1: data beku 2 Des; aturan 12 strategi dari kode; koreksi metode exit §5; gerbang T2 diperbaiki. Belum ada uji |
| 2026-12-03 | T1 data + mesin + test | commit `tm1(T1)` | Snapshot beku 124.390 baris, 130 saham, 2021-09-02→2026-12-02, SHA-256 `9105fb8b7a8c7d486c24ee9684756c9f404fbf129be169985e0961e3f9aedabb`. `quant/research_tm1/` (data, signals, exits, engine = metrik+acak+syarat L1–L6); 11 test lolos, exit tetap-pullback identik dengan `simulate_exit` |
| 2026-12-03 | T2 gerbang reproduksi | commit `tm1(T2)` | **LULUS semua**: S1 611 trade / −0,440% / 1.419 sinyal; S2 404 / +0,79% / 1.017; S5 459 dan S6 1.382 sinyal tertutup identik; S7 Rp39.384.927. Info harian vs 15m (26 Agu–2 Des): U-LUAS memenuhi ambang A2; U-ASAL S2, S3, S4 tidak (n hanya 8–16). Angka: `output/research_tm1/t2_calibration.json` |
| 2026-12-03 | T3 uji 12 strategi | commit `tm1(T3)` | **0 dari 11 strategi per-trade lolos** (tidak ada KANDIDAT maupun LEMAH) di U-LUAS. Rata-rata net %/trade: S1 −1,16; S2 −0,53; S3 −0,78; S4 −1,07; S5 −0,19; S6 +0,81 (PF 1,10); S8 +0,36 (P1 −0,71); S9 −0,78; S10 −0,73; S11 −0,74; S12 −1,72. Tak satu pun batas bawah CI99 vs acak > 0. S7 portofolio Rp18→39,4 jt, DD −53,8% (vonis lama tetap). Tambahan data: IHSG beku ≤ 2 Des (R5 + yfinance), SHA-256 `898e107d920b25f2f1d82f4d17d058f4b20efac40da98d8d330e1561d9e2a13f`. Angka: `output/research_tm1/table_main.csv`, `summary.json` |
| 2026-12-03 | T4 profil risiko | `737af1a` (amandemen A2) + commit `tm1(T4)` | Akun Rp18 jt, 25%/trade, 100 trade acak (median akhir / DD median / DD 5% terburuk): S1 13,3 / −31 / −46; S2 15,6 / −22 / −36; S5 15,0 / −46 / −69; S6 18,7 / −43 / −67 (peluang rugi 48%); S8 18,7 / −27 / −47 (rugi 45%); S12 11,1 / −45 / −65. S7 12 bulan: 21,0 / −11 / −40 (rugi 30%); 54 bulan: 39,3 / −34 / −59. Angka: `output/research_tm1/t4_risk.{csv,json,png}` |
| 2026-12-03 | EKSPLORASI (di luar uji terkunci, atas pertanyaan user) | commit `tm1(eksplorasi)` | Bedah 239 trade /trades (exit jujur 15m): 154 trailing (net +1,75%), 85 SL (net −5,54%, 83 rugi > 3,5%); 60 dari 154 trailing tetap rugi bersih karena puncak cuma 2–5%. Impas butuh menang 76%, nyatanya 64%. 224 variasi cara jual × 5 strategi: trailing 2%/2% termasuk terburuk, kunci untung +3% memperburuk di semua strategi; S1 asal terbaik +1,26% masih kalah beli hari acak tahan 20 hari di saham yang sama (+2,54%). Tidak mengubah aturan/vonis. `explore_*.py`, `output/research_tm1/explore_*.csv` |
| 2026-12-03 | T5 time machine satu rencana | `26bf9f8` (amandemen A3) + commit `tm1(T5)` | `quant/research_tm1/timemachine.py` (CLI); 17 test lolos. Contoh BUMI & DEWA × 3 rencana × jendela 120/250/750 di `output/research_tm1/t5/`. 750 hari: BUMI +10/−7 10h target 38%, rata net −0,63%; DEWA +20/−10 20h target 37%, +1,73%. Hasil antar jendela berubah tanda pada beberapa rencana. Angka peluang **belum teruji** (T6) |
| 2026-12-03 | T6 uji kejujuran (GERBANG) | `7586aec` (amandemen A4) + commit `tm1(T6)` | **GAGAL.** 20 saham (dari 33 likuid), P1 1.848 dan P2 4.090 titik. Jendela terpilih di P1 = 120 hari (selisih 3,1); di P2 selisih rata 5,0 tapi kelompok terburuk (n≥30) 15,8 (> 10): kata mesin 54% → nyata 38%. Jendela 750 lolos di P2 (2,7 / 4,8) tetapi gagal di P1 (8,1 / 12,9) dan tidak boleh dipilih dari P2. Info: skill vs satu angka sama +4…+10% di P2, negatif di sebagian P1; hampir sama dengan frekuensi kejadian nyata; titik 'rata net > 0 di tiga jendela' hasil nyatanya P1 −2,75% vs lain −1,48%, P2 −1,02% vs −1,05%. Konsekuensi: halaman Rencana Trade **tanpa angka peluang dan tanpa vonis 'condong untung'**. `output/research_tm1/t6_*` |
| 2026-12-03 | T7 laporan | commit `tm1(T7)` | `reports/research_tm1_time_machine_20261203.md`. Rekomendasi: tidak ada strategi untuk uang riil maupun protokol uji maju baru; Pola A/B & R6 tetap uji maju tanpa perubahan; T8 hanya alat disiplin tanpa angka peluang, menunggu persetujuan user |
| 2026-12-03 | T8 halaman Rencana Trade | `98f2889` (plan TM2) + commit `tm2:` | Halaman `/rencana-trade`: lot dari rugi maksimum, titik impas, riwayat rencana sama, profil strategi, peringatan; tanpa angka peluang/vonis; log append-only. 738 test lulus, dicek di browser |

---

## Amandemen terkunci TM1-A1 (3 Des 2026, T0 — sebelum uji pertama)

Ditulis setelah **membaca kode**, sebelum satu pun uji TM1 dijalankan. Kalau bertentangan dengan §0–§10,
**bagian ini yang berlaku**.

### A1.1 Data beku
- Tanggal beku: **2026-12-02** (130 saham). Baris 2026-12-03 tidak dipakai: diambil 15:10 WIB (sesi belum
  tutup) dan baru 128 saham.
- Sumber: `stock_prices` `source='yahoo_history_incremental'` (mulai 2021-09-02), buang duplikat
  (ticker, tanggal), `apply_price_adjustments(write_cache=False)` — sama dengan `load_prices_fresh()`.
  Cache lama `quant/research_r1/cache/` **tidak** dipakai untuk uji utama.
- Langkah pertama T1: ekspor satu snapshot ke `quant/research_tm1/cache/prices_frozen.csv` (tidak
  di-commit), catat jumlah baris dan SHA-256 di §11. Semua tahap membaca snapshot itu.

### A1.2 Aturan persis S1–S4 (dari kode)
| No | Rumus | Baris sumber |
|---|---|---|
| S1 | `close[t]/close[t-2]-1 <= -0,05` ATAU (kaki drawdown) `close[t]/max(close[t-19..t])-1 <= -0,20` | `detect_signal.py` L67–68, L668, L671, L718–723; `research_r1/rules.py::detect_signals_for_ticker` |
| S2 | RSI14 `ewm(alpha=1/14, adjust=False)` > 60 | `detect_signal.py` L149, `rsi()`; `rules.py::momentum_signals` |
| S3 | `bottom = min(close[t-10..t-1])`; `close[t-1] < bottom*1,05` DAN `close[t] >= bottom*1,05` | `detect_signal.py` L174–175, `detect_bottom_rebound()` |
| S4 | (stoch %K14 [low/high] < 30 ATAU %B < 0,25 ATAU RSI14 < 45) DAN `close>open` DAN `close>close[t-1]`; `%B=(close-(sma20-2sd20))/(4sd20)`, sd sampel | `detect_signal.py` `stochastic_k()`, `fetch_recent()`, `detect_tins_bottom_to_top()` |

- Universe asal: S1 = 11 saham (`BUMI DEWA BRPT SMGR ESSA UNVR PTRO ENRG RAJA INET PSAB`), kaki drawdown
  tidak berlaku untuk SMGR dan INET. S2 = `BUMI DEWA BRPT DSSA`. S3 = `BUMI DEWA`. S4 = `TINS`.
- U-LUAS: kedua kaki S1 berlaku untuk semua saham (sama dengan U2 di R1-B).
- S4 di live membeli di close hari sinyal. Uji utama tetap **close t+1** (seragam); versi close t
  dilaporkan sebagai informasi.

### A1.3 Koreksi mesin exit (§5 salah menggambarkan metode R1-B)
- S1–S4 memakai logika `rules.py::simulate_exit` dengan `sl_rule='D-close'`:
  1. stop: bila `close <= entry*(1-SL)`, keluar di close;
  2. trailing (puncak = `high` hari-hari **sebelumnya** setelah entry, awalnya = entry): aktif bila
     puncak ≥ `entry*1,02`; bila `low <= puncak*(1-pullback)` keluar di `min(open, puncak*(1-pullback))`;
  3. urutan dalam hari: stop dulu, lalu trailing; batas waktu keluar di close.
- S1, S2: SL 3,5%, pullback 2%, maks 10 hari (`E-main`). S3: SL 3,5%, pullback 2%, tanpa batas hari
  (`E-notime`). S4: SL 3%, pullback 2% menjadi 2,5% bila `puncak/entry-1 >= 3%`, tanpa batas hari.
- Pullback S4 yang berubah belum ada di `simulate_exit`: dibuat fungsi TM1 yang untuk pullback tetap
  **wajib identik** dengan `simulate_exit` (diuji di T1).

### A1.4 Aturan S5, S6
- Persis `quant/forward_basket/run_patterns.py::features`: likuiditas ≥ Rp30 M dari 20 hari **sebelum**
  hari sinyal, indeks bar ≥ 60, saham dengan ≥ 80 bar, **jeda 5 hari** per saham, beli close t+1, keluar
  close hari ke-20 setelah entry.
- Mengikuti protokol uji maju: posisi **boleh tumpang tindih** (bukan 1 posisi per saham). Versi 1 posisi
  per saham dilaporkan sebagai informasi.

### A1.5 Aturan S8–S12 (`trader-scanner/scan.py::find_setups`, commit `3d0f4ef6986f4984b7c6bd46f7ff4f87744c3abd`)
| No | Rumus (c = close) |
|---|---|
| S8 | `c[t] > max(c[t-20..t-1])` |
| S9 | `c[t-5]/c[t-15]-1 > 0,10` DAN `(max(c[t-4..t])-min(c[t-4..t]))/c[t] < 0,05` |
| S10 | `c[t-1] < mean(c[t-20..t-1])` DAN `c[t] > mean(c[t-19..t])` |
| S11 | `RSI14[t] < 30` |
| S12 | `RSI14[t-1] < 30` DAN `c[t] > c[t-1]` |

- RSI memakai rumus yang sama dengan S2 (skill memakai Wilder dengan benih rata-rata sederhana pada data
  3 bulan; bedanya hanya di benih).

### A1.6 Aturan seragam
- Warm-up: sinyal dihitung mulai indeks bar 60 per saham (kecuali angka reproduksi T2 yang memakai
  warm-up asli R1-B 20 / R4 150).
- Likuiditas U-LUAS: rata-rata `close*volume` hari `t-20..t-1` ≥ Rp30 miliar (sama dengan A1.4).
  Berlaku juga di U-ASAL **hanya sebagai info**; U-ASAL tanpa filter likuiditas.
- Trade yang belum selesai sampai tanggal beku **dikeluarkan** dari statistik (jumlahnya dilaporkan).
- Periode ditentukan oleh tanggal sinyal. 1 posisi terbuka per saham per strategi untuk S1–S4, S8–S12.
- Pembanding acak: hari acak diambil dari saham yang sama, periode yang sama, dengan syarat warm-up dan
  likuiditas yang sama.

### A1.7 Gerbang T2 yang diperbaiki
| Uji | Cara | Lulus bila |
|---|---|---|
| S1 | fungsi R1-B apa adanya (portofolio, 2021-09-02→2025-11-28) pada snapshot beku | 611 trade ±2%; rata-rata net −0,440% ±0,05 pp |
| S1 sinyal | mesin sinyal TM1 (warm-up 20) vs R1-B U1 | 1.419 sinyal mentah ±1% |
| S2 | fungsi R4 apa adanya, P-ALL U1 | 404 trade ±2%; rata-rata net +0,79% ±0,05 pp; 1.017 sinyal mentah ±1% |
| S5, S6 | mesin TM1 vs `run_patterns.features` + jeda pada snapshot yang sama | daftar (saham, tanggal) **identik** |
| S7 | `basket_momentum.simulate` P3 2021-09-02→2026-11-30 | modal akhir Rp39.384.927 ±0,5% |

- Angka tabel protokol pola (A +1,2/+7,1/−3,5%; B +1,5/+6,1/−6,8%) menjadi **informasi**, bukan gerbang:
  skrip asalnya tidak tersimpan dan periodenya tidak bisa dipastikan.
- Cek harian vs 15m (S1–S4, sejak 26 Agu 2026) bersifat informasi, dibandingkan dengan ambang A2 R1-B
  (korelasi ≥ 0,60; selisih rata-rata ≤ 0,5 pp; arah ≥ 70%).

### A1.8 Tambahan riwayat
- Lab strategi keluar Pola B (`reports/research_exit_polaB_20261201.md`, kode `a6ea61c`): 16 cara keluar,
  terpilih tahan 40 hari, tetapi Des 2025–Okt 2026 −15,3%. TM1 tidak membuka ulang pilihan cara keluar.

---

## Amandemen terkunci TM1-A2 (3 Des 2026 — sebelum T4 dijalankan)

Ditulis setelah T3, **sebelum** satu pun simulasi T4 dijalankan. T4 tidak punya syarat lulus; vonis T3
tidak berubah.

**Masalah di §7 T4:** kalau tiap trade memakai persentase ekuitas, mengacak urutan **tidak mengubah
modal akhir** (perkalian bisa ditukar; beda hanya karena pembulatan lot). Persentil akhir dari acak
urutan saja tidak ada artinya.

**Aturan yang berlaku:**
1. **Versi A (acak urutan, semua trade historis):** sesuai rencana asli. Dipakai untuk turun terdalam,
   rugi beruntun, dan peluang pernah < 50% modal. Modal akhir dilaporkan mediannya saja.
2. **Versi B (ambil acak dengan pengembalian, 100 trade):** ukuran utama yang dibaca. Modal akhir
   median/P5/P95, peluang berakhir rugi, turun terdalam, rugi beruntun, peluang < 50%. 100 trade dipilih
   agar semua strategi dibandingkan pada panjang yang sama.
3. Keduanya 10.000×, seed `20261201`, akun Rp18 jt, 25% ekuitas per trade, lot 100, net sudah termasuk
   biaya 0,8%. Lot yang tidak terbeli (ekuitas terlalu kecil) = trade dilewati.
4. Trade dianggap **berurutan satu per satu** (tumpang tindih tidak dimodelkan). Harga lot memakai
   harga terkoreksi.
5. Universe: U-LUAS (utama); S1–S4 juga U-ASAL (info).
6. **S7:** return bulanan dari kurva ekuitas T3, bootstrap blok 3 bulan berurutan (melingkar). Bulan
   sebelum investasi pertama (pemanasan MA200) dibuang. Horizon A = seluruh jumlah bulan, B = 12 bulan.
   Turun terdalam dihitung di titik akhir bulan, jadi **lebih dangkal** daripada harian.

---

## Amandemen terkunci TM1-A3 (3 Des 2026 — sebelum T5 dijalankan)

Melengkapi hal yang tidak ditentukan §7 T5. Ditulis sebelum satu pun simulasi T5 dijalankan.

1. **Data:** snapshot beku (§A1.1). Baris `volume = 0` (bukan hari transaksi) dibuang dulu, baru rasio
   dihitung. Tidak ada pemotongan nilai ekstrem (dicek: tidak ada rasio close < 0,6 atau > 1,4).
2. **Jendela:** N rasio harian terakhir sampai tanggal acuan (`asof`, ikut dihitung); N = 120/250/750.
   Data setelah `asof` tidak boleh dipakai. Rasio tersedia < 60 → mesin menolak; < N → dipakai yang ada
   dan ditandai.
3. **Jalur:** blok 5 hari berurutan, awal blok acak seragam (tidak melingkar), disambung lalu dipotong
   sepanjang maksimal hari; 10.000 jalur; seed `20261201`.
4. **Harga beli** = titik awal jalur (dibeli di "close hari 0"); hari 0 tidak dicek.
5. **Urutan dalam satu hari:** `open ≤ stop` → keluar di open; `open ≥ target` → keluar di open;
   `low ≤ stop` → keluar di stop; `high ≥ target` → keluar di target; hari terakhir → keluar di close.
6. **Biaya** 0,8% dipotong sekali. "Untung" = net > 0.
7. **Kejadian nyata:** rencana yang sama dipasang di close setiap hari dalam jendela yang punya data
   lengkap sepanjang maksimal hari sesudahnya (tumpang tindih, jadi jumlahnya bukan sampel bebas).
8. **Kipas harga:** persentil 5/50/95 close per hari dari jalur **tanpa** stop/target.
9. Tidak dimodelkan: fraksi harga, ARA/ARB, antrean, suspensi.
10. Angka peluang T5 **belum boleh dipercaya** sebelum lolos T6.

---

## Amandemen terkunci TM1-A4 (3 Des 2026 — sebelum T6 dijalankan)

Melengkapi §7 T6. Ditulis sebelum satu pun prediksi T6 dihitung. Syarat lulus rencana **tidak diubah**.

**Masalah di §7 T6:** sampel disebut hanya di P2, padahal jendela harus dipilih di P1. Sampel dibuat di
kedua periode.

1. **Kalender:** semua tanggal unik di snapshot beku.
2. **Saham (20, tetap untuk P1 dan P2):** kumpulan = saham yang punya ≥ 251 baris `volume > 0` sampai
   hari kalender ke-251 dan rata-rata `close*volume` pada baris-baris itu ≥ Rp30 miliar (hanya data
   sebelum evaluasi dimulai). Diambil acak 20 dengan seed `20261201`.
3. **Tanggal:** P1 mulai hari kalender ke-251 (agar jendela 250 penuh), tiap 10 hari; P2 mulai hari
   pertama P2, tiap 10 hari.
4. **Titik sah:** saham bertransaksi di tanggal itu, ≥ 250 rasio tersedia sampai tanggal itu, dan hasil
   nyata lengkap (H hari transaksi sesudahnya) **tidak melewati akhir periodenya** (P1: 2023-12-29; P2:
   tanggal beku).
5. **Prediksi:** `timemachine.simulate` dengan `asof` = tanggal itu (beli di close-nya), 10.000 jalur.
   Jendela 750 belum penuh di seluruh P1 dan awal P2 (data mulai Sep 2021) — dipakai yang ada.
6. **Ukuran:** P(target) dikelompokkan per 10 poin; selisih = |rata-rata prediksi − frekuensi nyata| per
   kelompok; "selisih rata-rata" = rata-rata berbobot jumlah titik, tiga rencana digabung.
7. **Pilih jendela** dengan selisih rata-rata terkecil di P1 (seri → yang lebih pendek).
   **Gerbang:** jendela terpilih di **P2** harus: selisih rata-rata ≤ 5 poin DAN tidak ada kelompok
   (n ≥ 30) meleset > 10 poin. Jendela lain di P2 hanya info.
8. **Info (tidak mengubah vonis):** kalibrasi per rencana; P(stop) dan P(untung); skor Brier dibanding
   "satu angka sama untuk semua saham" (frekuensi nyata P1 per rencana) — untuk tahu apakah mesin
   memberi informasi, bukan sekadar benar rata-rata; frekuensi "kejadian nyata" sebagai penebak
   pembanding; titik yang rata net prediksinya > 0 di **ketiga** jendela vs hasil nyatanya.
9. Titik tidak saling bebas (tanggal sama bergerak bersama; horizon 20 hari tumpang tindih).

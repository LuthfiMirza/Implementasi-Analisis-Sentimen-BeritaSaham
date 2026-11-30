# R2 — Perbaikan Mesin Exit, Hitung Ulang P&L Jujur, & R1 Amandemen (Plan Eksekusi)

> **Status**: PLAN — siap dieksekusi oleh sesi Claude terpisah. Ditulis 30 Nov 2026.
> **Persetujuan user**: Tahap A & B **mengubah kode live** — disetujui user 30 Nov 2026
> ("setuju"). Tahap C riset saja (read-only).
> **Wajib baca dulu**: `reports/audit_r1_dan_pnl_forward_20261130.md` (kenapa plan ini ada) dan
> `reports/research_r1_gabungan_oos_2021_2025.md` (hasil R1).
> **Keputusan bisnis yang berlaku**: Challenge modal riil Rp18 jt **DITUNDA**. Plan ini tidak
> menyentuh trade `is_real = 1`.

---

## 0. Ringkasan untuk eksekutor

Tiga tahap, urutannya penting:

| Tahap | Isi | Ubah kode live? | Bergantung pada |
|---|---|---|---|
| **A** | Perbaiki mesin exit di `check_trailing_stop.py` + jembatan PHP; catat sinyal yang dilewati | Ya | — |
| **B** | Kolom "P&L jujur" terpisah untuk semua trade forward + tampilan di /trades/laporan | Ya (kolom & UI baru, data lama tidak ditimpa) | A (pakai fungsi exit yang sama) |
| **C** | R1 amandemen: kalibrasi ke replay 15m jujur, lalu uji 2021–2025 | Tidak | Bisa paralel dengan A/B (sesi lain), tapi memakai aturan exit yang sama |

Aturan umum untuk semua tahap:
- Repo: `/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app`.
  Baca `CLAUDE.md` di sana dulu.
- MySQL: `nc -z 127.0.0.1 3306`; kalau mati →
  `launchctl kickstart -k gui/$(id -u)/com.luthfimirza.mariadb.autostart`
  (cek `pgrep -fl mysqld` hanya 1 instance). Client: `/Applications/XAMPP/xamppfiles/bin/mysql
  -uroot -h127.0.0.1 sentimena_dashboard`.
- `git status -sb` di awal; file yang sudah dirty sebelum kamu mulai JANGAN disentuh/di-commit.
- Jangan `git add -A`. Stage file eksplisit. Commit per tahap, push ke `origin main`.
- `php artisan test` (suite penuh, ~4 menit, ~616 test) harus hijau sebelum commit Tahap A & B.
  Catatan: `HealthCheckTest` sudah tidak bergantung kondisi mesin.
- **Jangan pernah mengirim pesan Telegram dari test atau saat verifikasi.** Semua pemanggilan
  `send_telegram_alert` harus di-mock / dimatikan lewat flag dry-run.
- Jangan ubah/hapus nilai di kolom lama `trades` (`exit_price`, `pnl_percent`, `pnl_total`,
  `result`, `exit_date`) untuk trade yang sudah closed. Itu bukti skripsi.

---

## Tahap A — Perbaiki mesin exit live

### A.1 Masalah yang diperbaiki (sudah terverifikasi di audit)

Di `quant/drawdown_bounce_tracker/check_trailing_stop.py`:
1. `compute_snapshot` (baris ~110–197): kalau trigger tidak ada di bar terakhir, loop menelusuri
   SEMUA bar sejak entry dan memilih trailing stop dengan **puncak tertinggi**
   (`if best_trig is None or r_peak > best_trig["peak"]`, baris ~162), bukan yang **pertama**.
   Stop loss hanya dicek di blok `else` kalau tidak ada TS sama sekali → SL yang terjadi lebih
   dulu bisa "tertimpa" TS di masa depan. Trade yang telat terdaftar (135/214) kena lookahead.
2. `check_position` (baris ~202–360): baris `SYNC_ALERT_CLOSE` mencetak harga **nominal**
   (`ts_level_price = peak × (1 − pullback)` baris ~263/289; `sl_price = entry × 0,965` baris
   ~311/323; `entry × 0,97` baris ~297/308), bukan harga bar tempat trigger terjadi. Gap-down
   tidak pernah tercatat (56 dari 81 SL tercatat persis −3,50%).

Di `app/Console/Commands/CheckTrailingStopAlertCommand.php::syncAlertClosesToTradeJournal`
(baris ~63–135):
3. Fallback terakhir `if ($matched->isEmpty()) { $matched = $query->orderByDesc('entry_date')->get(); }`
   menutup **semua** posisi open ticker itu (lintas strategi & tanggal) dengan satu harga.

Di `app/Console/Commands/DetectDrawdownBounceSignalCommand.php::syncPositionToJournal`
(baris ~136–224):
4. Sinyal yang sengaja dilewati (blacklist, batas 3 posisi/ticker/strategi, Grade C, saham tidak
   ada) **tidak dicatat di MySQL**. 69 sinyal Agu–Nov 2026 hanya ada di `tracker.sqlite3`.

### A.2 Spesifikasi aturan exit yang benar (satu-satunya sumber kebenaran)

Buat modul baru **`quant/drawdown_bounce_tracker/exit_engine.py`** berisi fungsi murni (tanpa
I/O, tanpa yfinance, tanpa Telegram):

```python
def evaluate_exit(bars, entry_date, entry_price, strategy="GABUNGAN", max_hold_days=None) -> dict | None
```
- `bars`: DataFrame bar 15m (kolom `Open, High, Low, Close`, index waktu WIB), boleh berisi hari
  entry; fungsi sendiri yang membuang bar hari entry dan sebelumnya.
- Konstanta (salin dari kode lama, JANGAN diubah nilainya):
  - `PULLBACK = 0.02`; khusus `BOTTOM_TO_TOP`: `0.025` bila `(peak − entry)/entry ≥ 0.03`.
  - `TS_ACTIVATION = 1.02` (puncak ≥ entry × 1,02).
  - `SL_MULT = 0.965`; khusus `BOTTOM_TO_TOP`: `0.97`.
  - Cek kembali di kode lama apakah ada strategi lain dengan SL/pullback berbeda (mis. blok
    `0.97` di baris ~294–308 dan tier trailing di `test_trailing_profit_tiers.py`). Semua aturan
    yang sudah ada dipertahankan; yang diubah hanya **urutan** dan **harga keluar**.
- Algoritma — satu kali jalan kronologis, **berhenti di trigger PERTAMA**:
  ```
  peak = entry_price
  for bar in bars (sesudah hari entry, urut waktu):
      # 1) stop loss dulu (konservatif: dalam satu bar, rugi didahulukan)
      if bar.Close <= entry_price * SL_MULT:
          exit_price = bar.Close          # harga asli, termasuk gap-down
          if bar adalah bar pertama hari itu and bar.Open <= entry_price * SL_MULT:
              exit_price = min(bar.Open, bar.Close)   # gap-down saat pembukaan
          return {result: "stop_loss", exit_price, exit_at: bar.time, peak, ...}
      # 2) perbarui puncak dari High bar ini
      peak = max(peak, bar.High)
      # 3) trailing stop, hanya jika sudah aktif
      if peak >= entry_price * TS_ACTIVATION and bar.Close <= peak * (1 - pullback(peak)):
          return {result: "trailing_stop", exit_price: bar.Close, exit_at: bar.time, peak, ...}
      # 4) target waktu (kalau max_hold_days diberikan): close bar terakhir hari ke-N
  return None   # belum ada trigger
  ```
  Catatan desain: SL memakai **Close bar 15m** (sama seperti perilaku live sekarang); harga
  keluar = harga bar itu, bukan level nominal. Kalau ada alasan kuat memakai Low, itu
  keputusan user — tanya, jangan putuskan sendiri.
- Kembalikan juga `pullback_pct`, `unrealized_pct`, `trading_days`, dan `peak_ts` supaya
  pemakai lama (`format_status`, alert Telegram) tetap bisa menampilkan info yang sama.

### A.3 Ubah pemakai lama supaya memakai `exit_engine.evaluate_exit`

- `check_trailing_stop.py::compute_snapshot` → panggil `evaluate_exit`. Hapus logika
  `best_trig`/`r_peak > best_trig["peak"]` dan blok SL `else` lama.
- `check_trailing_stop.py::check_position` → `SYNC_ALERT_CLOSE|TICKER|PRICE|DATETIME|RESULT|...`
  memakai `exit_price` & `exit_at` dari `evaluate_exit` (harga bar asli), bukan
  `ts_level_price`/`sl_price`. Teks alert Telegram boleh tetap menyebut level TS/SL sebagai info,
  tapi tambahkan "harga keluar riil: RpX".
- Posisi yang terdaftar terlambat: `evaluate_exit` tetap dijalankan dari bar pertama sesudah
  hari entry → trigger pertama yang ditemukan (meski di masa lalu) yang dipakai, dengan
  `exit_at` = waktu bar itu. Ini menghapus lookahead.
- Format baris `SYNC_ALERT_CLOSE` tidak boleh berubah urutan kolomnya (dibaca PHP).

### A.4 Perbaiki jembatan PHP

`CheckTrailingStopAlertCommand::syncAlertClosesToTradeJournal`:
- Hapus fallback "tutup semua posisi open ticker ini". Kalau tidak ada trade yang cocok dengan
  `(ticker, entry_date, strategy_label)` → `warn` dan lewati. Kalau cocok > 1 (posisi ganda
  tanggal sama, strategi sama) → tutup semuanya (perilaku sah), tapi log jumlahnya.
- Tidak ada perubahan lain pada `Trade::close()`.

### A.5 Catat sinyal yang dilewati

- Migrasi baru: tabel **`skipped_signals`** (`id, ticker, strategy_label, trigger_date,
  entry_date, entry_price, signal_type nullable, reason` enum-like string:
  `blacklist|max_concurrent|grade_c|stock_missing|other`, `detail` text nullable, timestamps,
  unique `(ticker, strategy_label, entry_date, reason)`).
- `DetectDrawdownBounceSignalCommand::syncPositionToJournal`: di tiap `return` karena skip,
  `SkippedSignal::firstOrCreate([...])`. Jangan ubah keputusan skip-nya (aturan tetap sama).
- Backfill sekali (command `signals:backfill-skipped --from=2026-08-12`): bandingkan
  `tracker.sqlite3` tabel `signals` (kolom: `ticker, trigger_date, entry_date, entry_price,
  signal_type`) dengan `trades` (gabungan, non-SIMULASI); yang tidak ada di `trades` masuk
  `skipped_signals` dengan `reason='other'` dan `detail='backfill: alasan pasti tidak tercatat'`
  (alasan historis tidak bisa dipastikan). Lakukan hal serupa untuk `momentum_signals`,
  `bottom_rebound_signals`, `tins_bottom_to_top_signals` bila strukturnya memungkinkan;
  kalau tidak, laporkan saja.

### A.6 Test (wajib, tanpa jaringan & tanpa Telegram)

Python (`quant/drawdown_bounce_tracker/test_exit_engine.py`, jalan dengan
`python3 -m pytest quant/drawdown_bounce_tracker/ -q`):
1. SL kena lebih dulu, lalu harga naik tinggi → hasil `stop_loss` (bukan TS di masa depan).
2. TS aktif, pullback pertama ≥2% → keluar di close bar itu, walau puncak lebih tinggi muncul
   kemudian.
3. Gap-down pagi: bar pertama hari d dibuka di −6% → `exit_price` = harga bar (≈ −6%), bukan −3,5%.
4. TS belum aktif (puncak < +2%) dan harga turun 2% dari puncak → tidak keluar.
5. Bar hari entry diabaikan untuk puncak & trigger.
6. BOTTOM_TO_TOP: SL 3%, pullback 2,5% setelah +3%.
7. **Regresi kasus nyata**: bar 15m asli BRPT 2026-10-20 (ambil dari `intraday_prices`, simpan
   sebagai fixture CSV kecil) dengan entry 1195 → hasil `trailing_stop` @1180 pada
   2026-10-20 09:15 (bukan 1479,80 pada 27 Okt).
8. Test lama `test_check_trailing_stop_ff2.py` & `test_trailing_profit_tiers.py` tetap lulus,
   atau diperbarui dengan alasan tertulis di commit message kalau perilakunya memang berubah
   karena bug ini.

PHP (`tests/Feature/...`):
9. `SYNC_ALERT_CLOSE` untuk ticker tanpa trade yang cocok → tidak menutup posisi lain.
10. Sinyal yang di-skip (max_concurrent, grade C, blacklist) → baris `skipped_signals` tercipta;
    tidak ada `Trade` baru.

### A.7 Verifikasi & selesai

- Jalankan `python3 quant/drawdown_bounce_tracker/check_trailing_stop.py` HANYA dengan mode
  dry-run (tambahkan flag `--dry-run` yang mematikan Telegram & tidak menulis
  `open_positions.json`), cek output untuk 3 posisi open sekarang (TINS ×2, BRPT) masuk akal.
- `php artisan test` hijau; `vendor/bin/pint` untuk file PHP yang diubah.
- Commit: `fix(exit): first-trigger chronological exit engine + real fill prices + log skipped signals`.
- Tambahkan entri di `plan.md` ("Fase R2-A") 5–10 baris.

---

## Tahap B — Hitung ulang P&L jujur (tanpa menimpa data lama)

### B.1 Kolom baru di `trades` (migrasi, semua nullable)
`honest_exit_price decimal(12,2)`, `honest_exit_at datetime`, `honest_result string(30)`,
`honest_pnl_percent decimal(8,3)` (kotor), `honest_pnl_percent_net decimal(8,3)` (setelah biaya),
`honest_fee_pct decimal(5,3)`, `honest_method string(60)` (mis. `exit_engine_v1_15m`),
`honest_note string(255)`, `honest_computed_at datetime`.

### B.2 Command `trades:restate-honest-pnl`
- Opsi: `--dry-run` (default tampilkan ringkasan, tidak menulis), `--write`, `--fee=0.8`,
  `--strategy=` (default semua strategi forward).
- Cakupan: `status='closed' AND is_real=0 AND (notes IS NULL OR notes NOT LIKE 'SIMULASI%')`.
  Trade `is_real=1` dan baris SIMULASI tidak disentuh.
- Untuk tiap trade: ambil bar 15m `intraday_prices` (kolom `stock_code` bisa ber-suffix `.JK`;
  kolom interval bernama `` `interval` `` = `'15m'`), jalankan **`exit_engine.evaluate_exit` yang
  sama dengan Tahap A** (panggil via `Process` ke skrip Python kecil
  `quant/drawdown_bounce_tracker/restate_honest_pnl.py` yang menerima JSON di stdin dan
  mengembalikan JSON — supaya aturan tidak diduplikasi di PHP).
- `max_hold_days`: pakai perilaku live (cek apakah posisi live benar-benar ditutup di hari ke-10;
  di data forward tidak ada exit `time_target`, jadi kemungkinan besar `None` + cap aman 10 hari
  untuk replay). Tulis keputusannya di laporan.
- Kalau bar 15m tidak tersedia (mis. sebelum ~26 Agu 2026) → `honest_method='no_15m_data'`,
  kolom angka dibiarkan NULL. Jangan mengarang dari bar harian.
- Isi `honest_note` bila hasil jujur beda arah dari hasil lama (mis. "lama TS +23,8%, jujur TS −1,3%").

### B.3 Tampilan
- `/trades/laporan`: untuk strategi forward, tampilkan **dua kolom berdampingan**: "Tercatat
  (lama)" dan "Jujur (setelah biaya)". Kartu ringkasan memakai angka **jujur** bila tersedia,
  dengan label kecil "angka lama: …".
- Banner jelas di atas laporan: "Angka forward sebelum 1 Des 2026 dihitung ulang karena bug
  mesin exit — lihat reports/audit_r1_dan_pnl_forward_20261130.md".
- Halaman detail trade (`trades.show`): tampilkan `honest_*` bila ada.
- Bagian baru "Sinyal dilewati" (dari `skipped_signals`, Tahap A) — jumlah per alasan.
- Kartu "Transaksi Riil" (`is_real`) tidak berubah.

### B.4 Laporan & test
- `reports/restatement_forward_pnl_20261201.md`: per strategi (gabungan, momentum,
  bottom_rebound, bottom_to_top, bsjp bila ada 15m): n, rata-rata lama vs jujur kotor vs jujur
  net, WR, PF, jumlah trade yang berubah arah, 10 selisih terbesar. Plus ringkasan sinyal dilewati
  (hitung juga hasil jujurnya, seperti di audit §5).
  Sanity check wajib: untuk GABUNGAN, angka jujur harus dekat dengan audit
  (≈ +0,5% kotor / ≈ −0,3% net, n≈214). Kalau jauh berbeda, cari tahu kenapa sebelum menulis.
- Test PHP: command `--dry-run` tidak menulis; `--write` mengisi kolom `honest_*` dan tidak
  mengubah kolom lama; trade `is_real=1` & SIMULASI dilewati.
- Commit: `feat(trades): honest P&L restatement columns + laporan side-by-side`.
- Entri `plan.md` ("Fase R2-B").

---

## Tahap C — R1 amandemen (riset, read-only)

Dasar: `docs/research/R1_PLAN_gabungan_oos_2021_2025.md` + kode `quant/research_r1/`.
Tulis amandemen bertanggal di **akhir** file plan R1 (jangan edit isi lama):

### C.1 Amandemen A1 — patokan kalibrasi
- Ground truth kalibrasi **bukan lagi** kolom `pnl_percent` di `trades`, melainkan **replay 15m
  jujur** memakai `exit_engine.evaluate_exit` (Tahap A) atas **semua sinyal detektor** di
  `tracker.sqlite3` tabel `signals`, entry `2026-08-26`–`2026-11-27` (bar 15m tersedia),
  dengan aturan portofolio live yang berlaku saat itu (maks 3 posisi per ticker per strategi).
- Kalau Tahap A belum selesai saat Tahap C dimulai: salin spesifikasi A.2 ke
  `quant/research_r1/exit15m.py` dan beri catatan untuk diganti nanti; aturannya harus identik.

### C.2 Amandemen A2 — aturan stop loss di simulator harian
Live memakai **Close bar 15m ≤ SL**. Bar harian tidak bisa meniru itu persis. Sebelum melihat
hasil 2021–2025, uji tiga aturan harian di periode kalibrasi dan pilih satu berdasarkan
kecocokan dengan ground truth C.1:
- `D-low`: keluar bila `low ≤ SL` (aturan R1 lama — terbukti terlalu keras: 130 SL vs 75).
- `D-close`: keluar di `close` bila `close ≤ SL`.
- `D-mid`: keluar di `SL` bila `low ≤ SL × 0,99` (toleransi 1%), selain itu lanjut.
Kriteria pilih (dikunci sekarang): korelasi return per trade dengan ground truth **≥ 0,60**,
selisih rata-rata **≤ 0,5 pp**, kecocokan arah **≥ 70%**. Pilih yang lolos dengan korelasi
tertinggi. Kalau tidak ada yang lolos → **berhenti**, laporkan, jangan lanjut ke 2021–2025.
Aturan pilihan dipakai sebagai E-main; dua lainnya dilaporkan sebagai batas atas/bawah.

### C.3 Jalankan uji utama
Persis §6.2–§8 plan R1, **ambang H1–H6 tidak berubah**, biaya 0,8%, akun Rp18 jt 3 slot,
U1 & U2, pembanding beli-diamkan/IHSG/entry acak, sensitivitas §7.

### C.4 Output
- `reports/research_r1b_gabungan_oos_2021_2025.md` (laporan baru; laporan R1 lama tetap ada).
- Bagian "Vonis" + tabel H1–H6 + ringkasan awam 5 kalimat di atas.
- Entri `plan.md` ("Fase R1-B").
- Commit: `research(r1b): amended calibration (honest 15m) + 2021-2025 OOS`.

---

## Hasil yang dikirim balik ke sesi utama (tempel ini)

1. **Tahap A**: hash commit, daftar file diubah, hasil test (python & PHP), output dry-run 3
   posisi open, jumlah baris `skipped_signals` hasil backfill.
2. **Tahap B**: hash commit, tabel per strategi (lama vs jujur kotor vs jujur net, n, WR, PF),
   screenshot atau teks kartu ringkasan /trades/laporan sesudah perubahan.
3. **Tahap C**: hasil kalibrasi A1/A2 (aturan harian yang dipilih + angka), vonis R1-B, tabel
   H1–H6, ringkasan awam, hash commit.

## Larangan

- ❌ Jangan mengubah nilai konstanta strategi (SL 3,5%, TS 2%, aktivasi +2%, trigger −5%/−20%)
  — yang diperbaiki hanya urutan evaluasi dan harga keluar.
- ❌ Jangan menimpa kolom lama trade yang sudah closed; jangan menghapus trade.
- ❌ Jangan menyentuh trade `is_real = 1`, setting `position_sizing_*`, atau membuka/menutup
  posisi riil.
- ❌ Jangan mengirim Telegram dari test/verifikasi.
- ❌ Jangan memilih parameter terbaik dari sensitivitas; jangan menambah filter baru.

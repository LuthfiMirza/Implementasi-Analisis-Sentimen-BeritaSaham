# UI1 — Tampilan "terminal trading" yang mudah dipakai — Plan

> Status: PLAN, belum dikerjakan (4 Des 2026). Dieksekusi lewat Codex per fase, mengikuti
> `../WORKFLOW-CODEX.md` (langkah 1 rencana → 2 kerjakan → 3 review + tes → 4 tutup).
> Satu fase = satu tugas Codex. Jangan gabung fase.

## 1. Tujuan

Web terasa seperti terminal trading (contoh rasa: Stockbit): buka satu saham, semua yang perlu
ada di satu layar; menu sedikit dan jelas; angka rapi; cepat dipakai harian.

Bukan tujuan: menambah sinyal beli, angka peluang, atau fitur yang membuat riset gagal terlihat seperti
saran. Lihat larangan di §3.

## 2. Masalah sekarang (dari kode, 4 Des 2026)

| Masalah | Bukti |
|---|---|
| Menu terlalu banyak dan datar | 16 item di sidebar (`resources/views/layouts/app.blade.php` baris 29–46), campur harian, riset, dan audit |
| Halaman raksasa | `trades/stockbit_portfolio` 1.620 baris, `analytics/index` 1.399, `trades/laporan` 1.173, `trades/index` 978 |
| Info satu saham tersebar | Chart di `/trades/{id}`, berita di `/news`, prediksi di `/analytics`, evaluasi di `/evaluasi/{code}`, rencana di `/rencana-trade` |
| Ikon sidebar SVG tulisan tangan | path `icon` manual, padahal standar proyek `<x-heroicon-o-*>` |
| Gaya tidak seragam | tiap halaman punya kartu/warna/tabel sendiri |

## 3. Larangan (wajib dipatuhi Codex di semua fase)

1. **Tidak ada** label "BELI/JUAL/rekomendasi", angka peluang menang, atau vonis "condong untung".
   Prediksi DSS/model tetap berlabel lemah (akurasi arah ±40%, BUMI/DEWA jangan dipakai).
2. Semua hasil uji coba/paper diberi label "tanpa uang / bukan saran beli". Kotak B-S8 dan rata-rata yang
   disembunyikan sampai 40 pasangan **tidak boleh diubah perilakunya**.
3. Jangan ubah aturan uji maju (Pola A/B, B-S8, FWD-R6/R6A, tanda manual), skrip Python di `quant/`,
   jadwal `routes/console.php`, skema database, atau data di `storage/app/*/log.jsonl`.
4. Tidak ada order otomatis ke broker, tidak ada kirim Telegram baru.
5. Ikon: `<x-heroicon-o-{nama}>`, **tanpa emoji**.
6. Warna harga gaya IDX: naik hijau, turun merah, tetap abu-abu/kuning. Angka format Indonesia
   (`1.234,5`), rata kanan, font angka tabular (`tabular-nums`).
7. Setelah ubah Blade/CSS: `npm run build`. Sebelum selesai: `php artisan test` penuh hijau,
   `vendor/bin/pint` pada file PHP yang diubah.
8. Jangan `git add -A`; jangan commit/push (Claude yang commit setelah dicek).
9. URL lama tetap jalan (redirect bila dipindah), supaya bookmark dan test tidak patah.

## 4. Fase

> **Koreksi 4 Des 2026 (setelah cek layar user):** bar atas SUDAH punya pencarian `Ctrl K`, status
> "Market: OPEN/CLOSED", jam WIB, dan **ticker berjalan** (widget TradingView ticker-tape,
> `layouts/app.blade.php` ±baris 150–320). Semuanya **dipertahankan**, tidak dibuat ulang. F1 hanya
> menambah: status sesi lebih rinci (Pra-buka/Sesi 1/Istirahat/Sesi 2/Tutup) dan label "harga tertunda".

### F0 — Halaman login profesional (kecil, boleh paralel dengan F1)
- Sekarang: halaman bawaan Laravel Breeze (logo Laravel, latar abu terang) — tidak cocok dengan app yang gelap.
- Jadi: latar gelap senada app, dua kolom di desktop. Kiri: nama **KeySignal** + logo sendiri (SVG sederhana,
  bukan logo Laravel), satu kalimat "Riset dan jurnal trading saham IDX", tiga poin kecil (Jurnal & rencana trade ·
  Berita & sentimen · Uji maju tanpa uang). Kanan: kartu form (label "Email atau username" bila memang
  diterima backend; cek dulu), tombol lihat password (heroicon `eye`), "Ingat saya", tombol Masuk.
- Teks dalam bahasa Indonesia; di HP satu kolom (form saja + logo).
- Berlaku untuk semua halaman `layouts/guest` (login, lupa password, reset, register) dan `application-logo`.
- **Tidak** mengubah logika auth, route, atau rate limit.
- Selesai bila: test login yang ada tetap hijau; test baru: halaman login tidak lagi memuat logo Laravel dan
  memuat "KeySignal"; screenshot desktop & HP dicek Claude.

### F1 — Kerangka & menu (fondasi, kerjakan pertama)
- Sidebar dikelompokkan (bisa dilipat per grup), urutan:
  - **Pasar**: Dashboard, Berita, Market Alerts, Market Intelligence
  - **Saham**: Watchlist, Prediksi (label "riset, akurasi lemah")
  - **Trading**: Rencana Trade, Trade Journal, Live Monitor, Signal Radar, Radar Log, BSJP Tracker
  - **Riset**: Lab Pola, Backtest DSS, Evaluasi Model, Audit Sentimen (default terlipat)
  - **Admin** (hanya admin)
- Ganti path SVG manual ke heroicons.
- Bar atas tetap: kotak cari saham (sudah ada `/universal-search`), jam WIB, status pasar
  (Pra-buka / Sesi 1 / Istirahat / Sesi 2 / Tutup, hari libur dari data yang ada bila tersedia),
  pita kecil IHSG (harga + % hari ini) dari data yang sudah ada.
- Pintasan keyboard: `/` atau `Ctrl+K` fokus ke pencarian; `Esc` tutup.
- Selesai bila: semua route lama masih 200/302 seperti sebelumnya; test baru untuk grup menu
  (item riset ada di grup Riset, admin tersembunyi untuk non-admin) dan status pasar (jam → label).

### F2 — Komponen seragam (design system kecil)
- Blade component baru di `resources/views/components/ui/`: `card`, `stat`, `badge`
  (varian naik/turun/netral/peringatan/paper), `table` (header lengket, angka rata kanan),
  `price-change` (format + warna), `empty-state`, `section-header`.
- Token warna/jarak di Tailwind config (bukan warna acak per halaman).
- Terapkan dulu ke **dua** halaman saja: Dashboard dan Trade Journal (`trades/index`), sisanya fase lain.
- Selesai bila: tampilan dua halaman itu memakai komponen; test render komponen
  (`price-change` +1,5% hijau, −2% merah, 0 netral; format angka Indonesia).

### F2b — Bersihkan klaim lama dan ajakan beli di web (disetujui user 4 Des 2026; setelah F2 selesai)
Klaim yang sudah dicabut (lihat `GEMINI.md` §2) masih tampil. Lokasi (cek ulang nomor baris):

| Lokasi | Yang tampil |
|---|---|
| `resources/views/trades/radar.blade.php` ±121–143 | "Grade A+ (100% Porsi)", "Grade A+ (WR 72.6% • PF 7.57)", "Grade A (WR 59.7%)" |
| `resources/views/trades/radar.blade.php` ±511, ±643 | "Backtest Terbukti: WR 66.7% (+84.66%)", "Backtest: +453.83% (WR 50% …)" |
| `app/Services/Trading/SignalRadarService.php` ±293–297, ±577–578 | saran "Eksekusi penuh …", "Setup Sempurna (WR 72.6%): Beli Penuh 100% Pre-Closing" |
| `app/Services/Trading/TradeQualityGraderService.php` ±457 | label grade yang diteruskan ke tampilan (telusuri) |
| `resources/views/trades/index.blade.php`, `trades/show.blade.php` | badge "GRADE …" |

Ubah menjadi:
- Hapus semua angka WR/PF/return hasil backtest lama dan semua kalimat ajakan beli atau porsi ("Beli Penuh",
  "100% Porsi", "Eksekusi penuh", "High Conviction").
- Badge grade tetap ada tetapi netral (tanpa warna "bagus"), dengan keterangan "skor lama, bukan bukti untung".
- **Hanya teks dan tampilan.** Logika skor/grade, auto-skip, pencatatan paper trade, command, jadwal, dan
  isi pesan Telegram **tidak diubah** di fase ini.
- Selesai bila: test halaman radar, trades, dan detail trade tidak memuat "WR 72", "PF 7", "Beli Penuh",
  "100% Porsi", "Backtest Terbukti"; keterangan "bukan bukti untung" ada; semua test lama hijau.

**Tambahan (disetujui user 5 Des 2026): kartu ringkasan di `/trades`.**
Data 5 Des 2026, trade `gabungan` tertutup: kartu "Total PnL +Rp192 jt" terdiri dari 292 trade `SIMULASI`
backtest (+Rp140,6 jt), 207 trade forward paper yang sudah dihitung ulang (lama +Rp49,8 jt, **jujur
−Rp15,3 jt** setelah biaya), 16 trade tanpa hitungan jujur (±Rp1,5 jt), 1 trade riil (+Rp0,2 jt).
- Tiga kartu ringkasan (Total PnL, Win Rate, Episode) memakai angka jujur dari
  `TradeController::buildHonestCardSummary()` yang sudah ada (jangan ubah cara hitungnya, jangan tulis ke
  database), berlabel "forward paper, jujur, setelah biaya 0,8%, n = ...".
- Angka lama untuk trade yang sama ditulis kecil: "hitungan lama (menggelembung): ...".
- Satu baris keterangan: jumlah trade SIMULASI backtest yang tidak dihitung, dan jumlah trade yang belum
  punya hitungan jujur. Bila `has_honest` false: tampilkan "belum ada hitungan jujur", bukan angka lama sebagai
  angka utama.
- Kartu Transaksi Riil, daftar posisi, kotak B-S8, dan halaman laporan tidak berubah.
- Tes invarian F2 untuk tiga kartu itu diperbarui dengan sengaja; tes baru: trade SIMULASI tidak masuk,
  angka utama = jumlah `honest_pnl_percent_net` × nilai posisi, angka lama berlabel.

Belum diputuskan (perlu keputusan user, bukan bagian F2b): teks yang sama di pesan Telegram dan porsi per
grade di logika.

### F3 — Halaman satu saham "ala terminal" (fitur utama)
- Halaman `/stocks/{code}` (route sudah ada) jadi layar tiga kolom di desktop:
  - **Kiri**: watchlist ringkas (klik = pindah saham tanpa keluar halaman).
  - **Tengah**: chart harian/intraday (pakai `TradeChartService`/komponen chart yang ada, timeframe
    tab 5m/15m/1D), di bawahnya tab: Berita & sentimen · Ringkasan teknikal (RSI, MA20, volume relatif,
    likuiditas 20 hari) · Riwayat trade saya di saham ini.
  - **Kanan**: info kunci (harga, % hari ini, rentang hari, volume, nilai transaksi, asing bila ada),
    tombol **"Buat Rencana Trade"** yang membuka `/rencana-trade` dengan saham & harga terisi,
    prediksi model dengan label lemah (BUMI/DEWA: "jangan dipakai").
- Mobile: kolom ditumpuk (info → chart → tab).
- Pencarian di bar atas mengarah ke halaman ini.
- Selesai bila: test halaman tampil untuk saham contoh (`Stock::factory` BBCA), tidak ada kata
  "BELI"/"peluang menang"; tombol rencana membawa query `?ticker=&harga=`; halaman cepat
  (tidak ada query N+1, cek jumlah query di test).

### F4 — Watchlist lebih berguna
- Tabel watchlist: harga, % hari ini, volume relatif, nilai transaksi, sentimen berita 3 hari,
  sparkline 20 hari kecil. Urut per kolom (klik header), simpan urutan di localStorage.
- Tambah/hapus saham langsung dari halaman saham (F3) dengan ikon bintang (heroicon `star`).
- Selesai bila: test tambah/hapus watchlist dari halaman saham; urutan default stabil.

### F5 — Rapikan halaman raksasa
- Pecah `trades/stockbit_portfolio`, `analytics/index`, `trades/laporan` jadi partial per bagian
  (tanpa mengubah isi/angka), pakai komponen F2.
- Bagian panjang diberi tab atau "lihat selengkapnya".
- Selesai bila: output HTML angka kunci sama dengan sebelum refactor (snapshot test teks angka),
  semua test lama hijau.

### F6 — Kenyamanan harian (kecil-kecil)
- Mode padat (density) on/off, disimpan per browser.
- Waktu "data per ..." di tiap kartu yang angkanya bisa basi (harga, prediksi, uji maju).
- Toast seragam untuk sukses/gagal form.
- Halaman 404/500 bergaya sama.

### R — Alat bantu riset trading (USULAN, menunggu persetujuan per butir)
Semua alat ini **menampilkan bukti, bukan saran beli**. Urut dari yang paling berguna:
- **R1 Papan Uji Maju**: satu halaman berisi semua uji tanpa uang yang berjalan (Pola A, Pola B, B-S8,
  FWD-R6/R6A, tanda manual): aturan singkat, mulai kapan, jumlah trade/pasangan vs syarat evaluasi, tanggal
  evaluasi, status ("mengumpulkan data" / "siap dievaluasi"). Rata-rata hasil disembunyikan sampai syarat
  protokol terpenuhi. Hanya membaca `storage/app/forward_*/log.jsonl` dan `output/forward_*/latest.json`.
- **R2 Arsip Temuan Riset**: daftar ide yang sudah diuji beserta vonisnya (lulus/gagal, angka kunci, link
  laporan), dari `plan.md`/`reports/`. Ada pencarian, supaya ide yang sudah gagal tidak diulang.
  Isinya file data terkurasi (mis. `config/research_findings.php`), bukan parsing otomatis plan.md.
- **R3 Screener**: saring saham likuid dengan kondisi teknikal (RSI, MA20/50/200, volume relatif, %
  hari ini, likuiditas 20 hari). Hasil = daftar saham, tanpa peringkat "terbaik", dengan catatan "kondisi ini
  belum terbukti untung". Tombol "Usulkan jadi aturan uji" hanya menyalin kondisi ke catatan, tidak memasang uji.
- **R4 Evaluasi disiplin**: dari log Rencana Trade dan trade riil: berapa trade punya rencana, berapa
  keluar sesuai stop rencana, rugi terbesar vs rugi maksimum rencana. Tujuannya menilai kebiasaan, bukan strategi.
- **R5 Kekuatan relatif**: grafik saham vs IHSG (garis rasio) di halaman saham (F3).
- Kalender emiten (dividen, laporan keuangan, libur bursa) **ditunda**: belum ada sumber data yang bisa dipercaya.

## 5. Urutan & cara eksekusi di Codex

F0 + F1 → F2 → F2b → F3 → R1 → F4 → R2 → F5 → F6 (R3–R5 setelah dinilai). Satu fase per chat Codex. Setelah tiap fase: Claude cek di browser,
commit & push, catat di `plan.md`.

### Prompt langkah 1 untuk Codex (contoh F1; ganti nama fase untuk fase lain)

```text
Tujuan: kerjakan fase F1 di laravel-app/docs/UI1_PLAN_tampilan_terminal_trading.md (baca seluruh file, terutama §3 Larangan). Saat ini: sidebar 16 item datar dengan ikon SVG manual di resources/views/layouts/app.blade.php. Hasil yang diharapkan: menu dikelompokkan Pasar/Saham/Trading/Riset/Admin, heroicons, status sesi bursa lebih rinci dan label harga tertunda di bar atas; pencarian Ctrl K, jam WIB, dan ticker berjalan TradingView yang sudah ada DIPERTAHANKAN; semua URL lama tetap jalan.
Panggil explorer untuk menelusuri layout, komponen, route, dan test terkait tanpa mengubah file. Berdasarkan temuannya, jelaskan lokasi kode, usulkan perubahan terkecil, dan sebutkan tes yang akan membuktikan hasilnya. Tunggu persetujuan saya sebelum mengedit.
```

Langkah 2–4 pakai prompt di `WORKFLOW-CODEX.md` apa adanya. Untuk langkah 3 tambahkan:
`Jalankan: cd laravel-app && npm run build && php artisan test && vendor/bin/pint --test <file PHP yang berubah>.`
Test Laravel memakai database testing terpisah (lihat `phpunit.xml`); jangan jalankan perintah yang menulis ke
database `sentimena_dashboard`.

## 6. Log
- 4 Des 2026: plan ditulis (belum ada kode yang berubah).
- 4 Des 2026: koreksi bar atas (sudah ada), tambah F0 login dan usulan alat riset R1–R5.
- 4 Des 2026: urutan F0 + F1 → F2 → F3 → R1 → F4 → R2 → F5 → F6 **disetujui user**. Mulai F0 dan F1 di Codex (chat terpisah).
- 4 Des 2026: **F0 selesai** (dikerjakan Codex, dicek Claude): halaman auth gelap KeySignal, pesan gagal login Indonesia (`lang/id/auth.php`); `php artisan test` 749 lulus; dicek desktop & HP. Sisa kecil: ikon mata tidak berganti saat sandi ditampilkan; pesan validasi lain & status email reset masih Inggris. Berikutnya F1.
- 4 Des 2026: **F1 selesai** (Codex, dicek Claude): menu berkelompok (`layouts/sidebar-nav`), jam bursa disatukan di `resources/js/market-session.js` (tiga hitungan lama salah: sesi 2 berakhir 15.00, Jumat/Senin-Kamis tertukar), pintasan `/`, label "Harga tertunda". Perbaikan Claude: garis gulir sidebar putih -> `slim-scrollbar`. `php artisan test` 750 lulus; `node --test tests/js/market-session.test.js` 6 lulus. Sisa: chip status bursa tidak tampil di HP (sama seperti sebelumnya); libur bursa belum dicek. Berikutnya F2.
- 4 Des 2026: F2b (bersihkan klaim lama dan ajakan beli) disetujui user, dikerjakan setelah F2.
- 5 Des 2026: **F2 selesai** (Antigravity, dicek Claude): 7 komponen `x-ui.*`, `App\Support\IndonesianNumber`, diterapkan ke Dashboard & Trade Journal. Tes invarian angka dijalankan ulang Claude pada tampilan LAMA (3 lulus) dan baru. Perbaikan Claude: OVER-EXPOSED kembali merah (sempat disamakan dengan WASPADA), spasi liar di persen IHSG. `php artisan test` 758 lulus. Belum diperbaiki (sudah ada sebelumnya): kartu posisi di HP melebar (kolom GRADE dan tombol terpotong); kartu "Total PnL (GABUNGAN)" masih `pnl_total` lama, bukan angka jujur `honest_*`. Berikutnya F2b.
- 5 Des 2026: kartu Total PnL `/trades` dimasukkan ke F2b (disetujui user).
- 8 Des 2026: kalimat ajakan beli di dua alert Telegram (`SendSelfRadarAlertCommand` "BUY SORE INI", `ScanBsjpMomentumCommand` "SIAP BELI") **dibiarkan dulu** atas keputusan user; jangan diubah atau diusulkan lagi kecuali diminta.
- 11 Des 2026: **F2b selesai** (Codex, dicek Claude): angka WR/PF/return lama dan ajakan beli dihapus dari Radar; badge GRADE netral berlabel "skor lama, bukan bukti untung"; tiga kartu `/trades` memakai angka jujur forward paper. `php artisan test` 830 lulus; kartu dicek visual dengan data contoh (browser meminta login). Perbaikan Claude: tombol radar BSJP "Catat Simulasi" -> "Catat ke Tracker BSJP" (menyimpan ke tracker yang disebut trading riil). Sisa: halaman BSJP Tracker masih memakai bahasa strategi "Beli Sore 15:50 x Jual Pagi"; pesan flash controller BSJP juga. Berikutnya F3.
- 11 Des 2026: **F3 selesai** (dikerjakan Claude): `/stocks/{code}` tiga kolom (watchlist, chart Lab Pola + tab berita/teknikal/riwayat, info kunci + prediksi berlabel lemah), `StockTerminalService`, tombol bintang watchlist, tombol Rencana Trade (`?ticker=&entry=`). Pencarian atas sudah mengarah ke sini. Tombol "Beli/Jual" di chart adalah alat tanda milik user, bukan saran. Prediksi dibaca dari log harian (tanpa memanggil API). `php artisan test` 835 lulus; dicek desktop & HP dengan data contoh. Berikutnya R1 Papan Uji Maju.
- 11 Des 2026: **R1 selesai** (Claude): `/uji-maju` (menu Trading > Uji Maju): Pola A/B, B-S8, FWD-R6/R6A, tanda manual; progres vs syarat protokol, hasil disembunyikan sampai syarat terpenuhi, peringatan data basi. `ForwardBoardService` hanya membaca log/latest. `php artisan test` 838 lulus; dicek desktop & HP. Berikutnya F4 watchlist.
- 11 Des 2026: **F4 selesai** (Claude): watchlist jadi tabel (harga, % hari ini, volume relatif, nilai transaksi, berita 3 hari, grafik 20 hari, label model), urut per kolom tersimpan di browser, default abjad; tombol bintang sudah ada di halaman saham (F3). Panel Relative Strength Ranking lama dipindah ke bawah tabel. `php artisan test` 839 lulus. Catatan: panel ranking itu masih menulis "Precision top-3: 52.65%" padahal uji PRED1 T8 tidak meluluskan peringkat relatif. Berikutnya R2.
- 12 Des 2026: **F4 lanjutan + R2 selesai** (Claude, commit atomik): panel Relative Strength Ranking dihapus dari watchlist (gagal uji PRED1); `/arsip-riset` (menu Riset) dari `config/research_findings.php` (21 temuan, sumber dicek test). `php artisan test` 843 lulus. Berikutnya F5.
- 12 Des 2026: **F5 selesai sebagian** (Claude, commit atomik): `/trades/laporan` jadi 5 tab, `/analytics` jadi 3 tab, tanpa mengubah isi (snapshot teks sebelum/sesudah identik, grafik di tab tersembunyi tetap tergambar, deep link `#tab`). `trades/stockbit_portfolio` TIDAK diubah: halaman HTML mandiri di luar layout, dipakai terpisah. `php artisan test` 845 lulus. Berikutnya F6.
- 14 Des 2026: **F6 selesai** (Claude, commit atomik): notifikasi toast seragam (10 halaman), tombol mode padat di bar atas (tersimpan per browser), "data harian per" di Prediksi dan waktu WIB terbaca di kartu Dashboard, halaman 404/500. `php artisan test` 851 lulus. **UI1 F0–F6 dan R1–R2 selesai.** Belum dikerjakan: R3–R5 (usulan, menunggu penilaian), pemecahan `stockbit_portfolio`, sisa kecil (ikon mata di login, pesan Inggris).
- 14 Des 2026: **R4 selesai** (Claude): `/disiplin` (menu Trading) membandingkan trade riil sejak 3 Des dengan Rencana Trade yang dicatat <=7 hari sebelum masuk: punya rencana, tidak lewat stop, rugi vs batas (biaya 0,8%), beli kebanyakan, posisi di bawah stop. Catatan BSJP Tracker tidak dihitung. `php artisan test` 853 lulus.

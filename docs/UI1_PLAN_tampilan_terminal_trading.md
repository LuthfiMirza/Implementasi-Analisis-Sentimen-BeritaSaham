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

## 5. Urutan & cara eksekusi di Codex

F1 → F2 → F3 → F4 → F5 → F6. Satu fase per chat Codex. Setelah tiap fase: Claude cek di browser,
commit & push, catat di `plan.md`.

### Prompt langkah 1 untuk Codex (contoh F1; ganti nama fase untuk fase lain)

```text
Tujuan: kerjakan fase F1 di laravel-app/docs/UI1_PLAN_tampilan_terminal_trading.md (baca seluruh file, terutama §3 Larangan). Saat ini: sidebar 16 item datar dengan ikon SVG manual di resources/views/layouts/app.blade.php. Hasil yang diharapkan: menu dikelompokkan Pasar/Saham/Trading/Riset/Admin, heroicons, bar atas dengan status pasar WIB dan pintasan / atau Ctrl+K ke pencarian, semua URL lama tetap jalan.
Panggil explorer untuk menelusuri layout, komponen, route, dan test terkait tanpa mengubah file. Berdasarkan temuannya, jelaskan lokasi kode, usulkan perubahan terkecil, dan sebutkan tes yang akan membuktikan hasilnya. Tunggu persetujuan saya sebelum mengedit.
```

Langkah 2–4 pakai prompt di `WORKFLOW-CODEX.md` apa adanya. Untuk langkah 3 tambahkan:
`Jalankan: cd laravel-app && npm run build && php artisan test && vendor/bin/pint --test <file PHP yang berubah>.`
Test Laravel memakai database testing terpisah (lihat `phpunit.xml`); jangan jalankan perintah yang menulis ke
database `sentimena_dashboard`.

## 6. Log
- 4 Des 2026: plan ditulis (belum ada kode yang berubah).

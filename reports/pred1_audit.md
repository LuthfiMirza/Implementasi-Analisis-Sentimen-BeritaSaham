# Audit PRED1 T1–T7 (Claude, 7 Des 2026)

## Putusan

| Tugas | Putusan | Hasil isi tugas |
|---|---|---|
| T1 pencatat dan penilai tebakan | **Lolos** | Jalan; 265 entri tepat waktu untuk penutupan 7 Des |
| T2 peringkat lintas saham, backtest | **Lolos** | 5 dari 130 tebakan berubah arah |
| T3 teks basi, BUY/SELL, keyakinan | **Dikembalikan** | Dua temuan di bawah; belum di-commit |
| T4 data beku | **Lolos** | 918 dari 965 saham, SHA-256 cocok (919 berkas) |
| T5 saham non-resmi, evaluasi DEWA | **Lolos** | P1e lulus tipis (+4,62 poin, 6 dari 8 fold; 2 fold terbaru negatif) |
| T6 peringatan gejolak | **Lolos** (kerjanya) | **Fiturnya gagal gerbang** (2025: 1,48×; 2026: 1,41×; syarat 1,5×); tidak dipasang |
| T7 mesin peringkat | **Lolos** | 3 tes kebocoran lulus; **T8 boleh dijalankan, sekali** |

## Yang saya jalankan sendiri

- `php artisan test`: 770 lulus (3962 assertions). Pint lulus. 32 tes Python lulus.
- `data.py --verify`: 919 berkas cocok.
- P1e, P2, dan P3 dev (termasuk audit kebocoran) diulang ke folder sementara: **tidak ada satu angka pun yang berbeda**.
- `prediction:log-daily --if-stale` dua kali: 265 baris baru (261 ok, 4 `data_unavailable`, 0 terlambat), jalan
  kedua tidak menambah apa pun, tidak ada kunci ganda. `prediction:score-log`: 261 menunggu 5 bar.
- Model, metadata, `data/stocks`, `data/IHSG.csv`: hash tidak berubah selama audit; berkas milik job otomatis
  tidak disentuh worker (waktu ubahnya masih November).
- Tampilan dicek desktop dan HP dari HTML hasil render (akun contoh tidak bisa login).

## Temuan T3 yang harus diperbaiki

1. **Dashboard menampilkan "Model: datar" untuk semua saham padahal model tidak ditanya.**
   `StockDashboardService.php:66` mengirim `watchlist_insights` kosong, lalu
   `dashboard/partials/sidebar.blade.php` mengisi status bawaan `Hold`. Watchlist untuk daftar yang sama
   menampilkan naik 12, turun 7, datar 1.
   Catatan: ini juga kesalahan plan. Saya menulis sidebar menampilkan BUY/SELL dari status model, padahal sejak
   dulu selalu `HOLD` bawaan.
   Perbaikan: bila tidak ada keputusan yang dihitung, **jangan tampilkan badge model**. Jangan menambah hitungan
   model di Dashboard. Tes: Dashboard tanpa insight tidak memuat teks "Model:".
2. **Analytics masih menulis "keputusan: Bullish Support (confidence Rendah)".**
   Sumber: `DecisionSupportService.php:1325`. Perbaikan: pakai `PredictionDisplay::statusLabel($status)` dan buang
   bagian confidence. Tes halaman Analytics dengan DSS sungguhan tidak memuat "Bullish Support" atau "confidence".

## Catatan, tidak memblokir

- **Jadwal ganda (sudah ada sebelum PRED1).** `schedule:run` dijalankan cron **dan** LaunchAgent
  `com.luthfimirza.sentimena.scheduler` tiap menit. Plist itu tanpa `AbandonProcessGroup`, sehingga job latar yang
  dimulainya ikut mati dan kuncinya tertinggal. Pada 17:15 keduanya memulai `prediction:log-daily`, hanya satu
  menulis keluaran, dan jalan 18:15 terlewat. Menambah `AbandonProcessGroup` bisa membuat job berjalan dua kali;
  mematikan salah satu penjadwal lebih aman.
  **Diperbaiki 7 Des 21:22 WIB (disetujui user):** LaunchAgent dimatikan, plist disimpan sebagai
  `com.luthfimirza.sentimena.scheduler.plist.disabled-20261207`; tinggal cron. Lima kunci job yang tertinggal
  (`scheduler:catch-up`, `refresh-price-history`, `retrain-volatile`, `retrain-production`, `evaluasi:refresh`)
  dihapus dengan `schedule:clear-cache` saat tidak ada job berjalan.
- Sesudah P1f, latih ulang mingguan berikutnya kemungkinan **mempromosikan model arah DEWA baru** secara otomatis:
  belum ada skor lama, dan skor baru (macro-F1 0,367) di atas acak (0,264). Gerbang tidak diubah.
- P1e hanya sampai Juni 2026 (jendela uji penuh terakhir).
- T7 pada 2016–2022: model kalah dari momentum polos, penurunan terdalam −68,8%, dan G1, G3, G5, G6 tidak
  terpenuhi. Peluang T8 lulus kecil. Aturan tetap tidak diubah.
- `prediction:score-log` belum dijadwalkan (tidak diminta plan); jalankan manual saat ingin melihat hitungan.

## Audit T3 (perbaikan) dan T8 — 8 Des 2026

**T3: lolos.** Dashboard tanpa keputusan model tidak lagi menampilkan badge; narasi Analytics menulis
"keputusan: Model: naik" tanpa confidence. Diperiksa dari HTML hasil render; `php artisan test` 770 lulus
(3971 assertions), Pint lulus. Diff `DecisionSupportService.php` juga memuat perapian gaya oleh Pint.

**T8: lolos sebagai pekerjaan, strateginya TIDAK LULUS** (G1, G3, G6 gagal).

- `p3_ranking.py` tidak berubah sejak audit T7; 919 berkas data beku cocok.
- Uji akhir saya jalankan ulang ke folder sementara untuk mencocokkan (kode, data, seed sama; bukan percobaan
  baru): tidak ada angka yang berbeda. Berkas hasil worker tidak ditimpa.
- Total dan drawdown akhir periode cocok dengan hitungan dari daftar 46 periode (selisih hanya cara menerapkan
  biaya beli/jual); IHSG cocok dari harga mentah. Berapa kali worker menjalankannya tidak bisa dibuktikan,
  tetapi kode dan data terkunci sehingga hasilnya tidak bisa disetel.
- Tidak ada di laporan worker: **seluruh kenaikan bergantung pada 3 dari 46 periode** (tanpa ketiganya −9,4%),
  dan per tahun sekitar 2023 +1%, 2024 +2%, 2025 +110%, 2026 −19%.
- Sesuai §8: riset arah berbasis harga/volume ditutup. Tidak ada pengulangan dengan setelan lain.

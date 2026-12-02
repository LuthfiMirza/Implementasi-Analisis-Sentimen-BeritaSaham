# Protokol Paper Forward Test — Keranjang Momentum (R6) & Keranjang + Rem Cepat (R6+A)

> **Ditulis & dikunci**: 1 Desember 2026, sebelum data forward pertama tercatat.
> **Sifat**: PAPER (tanpa uang riil, tanpa order ke broker, tanpa menyentuh tabel `trades`).
> **Perubahan aturan** hanya lewat amandemen bertanggal di bawah file ini, tidak boleh mengedit isi
> yang sudah ada.

## Kenapa

R6 adalah satu-satunya keunggulan yang terbukti di riset proyek (mengalahkan IHSG & keranjang acak
2004–2026), tapi turun terdalamnya −44% s/d −54%. R7 menunjukkan rem cepat (A) paling seimbang, tapi
A tidak terpilih oleh aturan pemilihan. Memilihnya setelah melihat hasil uji = *data snooping*. Jadi
**keduanya** diuji di data yang benar-benar baru, berdampingan.

## Dua portofolio paper

| Kode | Aturan |
|---|---|
| **FWD-R6** | Persis R6 S-MAIN (`docs/research/R6_PLAN_keranjang_momentum_filter_tren.md`) |
| **FWD-R6A** | R6 + varian A R7 (`docs/research/R7_PLAN_rem_risiko_keranjang.md`): IHSG close < MA50 → eksposur 50% |

Implementasi: `quant/research_r5/basket_risk.py::simulate` (flags `set()` dan `{"A"}`), yang
mereproduksi R6 persis. Universe = U-WIDE (130 saham `stock_prices`, `yahoo_history_incremental`,
`price_adjustments.json`), likuiditas 20 hari ≥ Rp30 miliar. Modal paper Rp18.000.000 masing-masing,
biaya 0,4% per sisi.

## Tanggal

- **Keputusan pertama**: close **30 Nov 2026** (hari bursa terakhir November).
- **Eksekusi pertama**: close **1 Des 2026**.
- **Evaluasi**: setelah **12 bulan** (akhir Nov 2027). Laporan antara tiap 3 bulan (deskriptif,
  tanpa keputusan).

## Pencatatan

- Dijalankan otomatis setiap hari bursa pukul 18:30 WIB (setelah `stocks:fetch-history` 15:10) oleh
  `php artisan research:forward-basket`.
  (Catatan 2026-12-02: jadwal digeser dari 17:15 ke 18:30. Koreksi 2026-12-03: job 17:15 pada 2 Des tidak berjalan sama sekali karena Mac
  tidur 14:31–18:23 (bukan karena bar Yahoo belum final); entri 2 Des dicatat manual pukul 19:37 dengan data final. HANYA jadwal yang berubah;
  aturan, parameter, dan data uji tidak berubah.)
- **Pengecekan bar final (2026-12-02):** setelah 16:30 WIB hari kerja, skrip menolak jalan (kode keluar 3) bila bar hari ini
  belum ada di IHSG atau di harga saham, atau cakupan saham kurang dari 80% dari hari sebelumnya. Command menyegarkan harga
  dan mencoba ulang (4 kali, jeda 10 menit); bila tetap belum final, command gagal TANPA menulis log. Hari libur bursa
  (hari kerja tanpa bar) berakhir sama dan itu wajar. Run manual yang sengaja memakai data lama: `--allow-stale`.
  Ini hanya mencegah entri dari data basi, tidak mengubah aturan uji.
- Setiap run **menambah** satu baris per portofolio per tanggal ke
  `storage/app/forward_basket/log.jsonl` (append-only; tanggal yang sudah tercatat tidak ditimpa).
  Isinya: tanggal data terakhir, status filter IHSG, eksposur, isi portofolio (saham, bobot, nilai),
  ekuitas, dan rencana aksi besok.
- Ringkasan terbaru: `output/forward_basket/latest.json`.
- **Kalau simulasi ulang di kemudian hari berbeda dari log** (misalnya karena data harga direvisi),
  **log yang dipakai untuk evaluasi**, karena log mencatat apa yang benar-benar diketahui saat itu.
- Peringatan otomatis di log kalau saham yang dipegang lompat |return harian| ≥ 35% (kemungkinan aksi
  korporasi yang belum ada di `price_adjustments.json`). Peringatan ini harus dicek manual.

## Kriteria evaluasi 12 bulan (dikunci)

Untuk masing-masing portofolio, dibandingkan dengan IHSG beli-diamkan pada periode yang sama:
- **E1** Return > IHSG.
- **E2** Turun terdalam ≤ 35%.
- **E3** Return > 0 setelah biaya.

**Lolos ketiganya** → layak dipertimbangkan untuk uang riil **dalam porsi kecil**, dengan protokol baru.
**Gagal satu pun** → tidak dipakai untuk uang riil. Hasilnya tetap dicatat di `plan.md`.

12 bulan tetap sampel pendek, jadi hasil bagus pun bukan jaminan. Tujuannya memastikan perilaku nyata
strategi tidak jauh lebih buruk dari simulasi.

## Amandemen 1 (1 Desember 2026) — tampil di /trades

Atas permintaan user, posisi paper juga **dicerminkan ke tabel `trades`** supaya terlihat di /trades:
- `strategy_label` = `basket_r6` (FWD-R6) dan `basket_r6a` (FWD-R6A), `is_real = false`, `signal_quality = basket`,
  catatan "PAPER — forward test ... Bukan transaksi riil".
- Disinkronkan oleh `research:forward-basket` (`App\Services\Trading\ForwardBasketTradeSyncService`) setelah
  simulasi: saham baru dipegang → trade open (harga beli rata-rata simulasi); saham dilepas → trade ditutup di
  harga jual simulasi, dengan alasan `rebalance` / `filter_tren_mati` / `rem_eksposur`.
- Perubahan porsi (rebalance parsial, rem 50%) **tidak** tercermin sebagai baris baru, jadi P&L di /trades
  per baris hanya gambaran. **Aturan strategi dan sumber evaluasi tidak berubah**: evaluasi tetap dari
  `storage/app/forward_basket/log.jsonl`.

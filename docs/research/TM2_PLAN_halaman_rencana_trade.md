# TM2 — Halaman "Rencana Trade" (T8 dari TM1) — Plan

> Status: SELESAI 3 Des 2026 (disetujui user 3 Des 2026: "Mulai T8"). Dasar: laporan
> `reports/research_tm1_time_machine_20261203.md`.

## 1. Tujuan
Alat **disiplin dan pengatur risiko** sebelum membeli: berapa lot yang boleh dibeli, rugi/untung dalam
rupiah, titik impas, riwayat rencana yang sama, dan peringatan. **Bukan peramal.**

## 2. Larangan (akibat T3 dan T6)
- Tidak ada angka peluang simulasi, kipas simulasi, atau vonis "condong untung / condong rugi".
- Riwayat ditampilkan sebagai **hitungan kejadian** dengan label "bukan ramalan".
- Tidak mengirim order, Telegram, atau menulis ke tabel `trades`. Tidak ada perubahan skema database.

## 3. Masukan
Saham, harga beli, harga stop, harga target, maksimal hari (1–60), modal (Rp), rugi maksimum (Rp),
opsional "sinyal asal" (S1–S6, S8–S12) atau "tanpa sinyal".

## 4. Hitungan (PHP, `TradePlanSizingService`)
- Fraksi harga IDX: < 200 → 1; 200–< 500 → 2; 500–< 2.000 → 5; 2.000–< 5.000 → 10; ≥ 5.000 → 25.
  Stop dibulatkan ke bawah, target ke atas (sisi yang lebih berat).
- Biaya 0,8% bolak-balik dari nilai beli. Risiko per lembar = (beli − stop) + 0,8% × beli.
- Lot = min(floor(rugi_maks / (risiko × 100)), floor(modal / (beli × 100 × 1,004))).
- Titik impas = risiko / (risiko + imbalan), imbalan = (target − beli) − 0,8% × beli; bila imbalan ≤ 0:
  "target tidak menutup biaya".

## 5. Data (Python, `quant/research_tm1/plan_data.py`, read-only)
- Harga DB `yahoo_history_incremental` + `price_adjustments.json`; baris volume 0 dibuang.
- Riwayat: rencana yang sama (persentase stop/target, maksimal hari) dipasang di close setiap hari pada
  jendela 120/250/750 hari: jumlah kena target, kena stop, waktu habis, rata-rata net, rata-rata rugi
  saat stop (termasuk gap). Mesin = `timemachine.run_plan` (sudah diuji).
- Peringatan: likuiditas 20 hari < Rp30 M; tren IHSG MA50 ≤ MA200; data < 250 hari; data usang
  (> 5 hari kalender); bar hari ini bisa belum final; harga beli beda > 5% dari close terakhir; ada hari tanpa transaksi dalam 20 hari;
  gap turun saat buka pernah melebihi jarak stop; posisi > 25% modal; lot 0; sudah ≥ 5 variasi hari ini.
- Profil strategi asal: dibaca dari `output/research_tm1/summary.json` dan `t4_risk.json`.

## 6. Pencatatan
`storage/app/rencana_trade/log.jsonl`, append-only. Setiap rencana yang dihitung dicatat sekali per
(user, tanggal, saham, beli, stop, target, hari). Halaman menampilkan jumlah variasi hari ini dan 20
rencana terakhir milik user beserta hasilnya kemudian (target/stop/waktu/berjalan), dihitung ulang dari
harga DB; log tidak pernah diubah. Beli dianggap di harga rencana pada tanggal data terakhir saat dicatat;
hasil dihitung dari hari transaksi sesudahnya.

## 7. Selesai bila
- [x] Test PHPUnit: tamu ditolak; halaman tampil; hitungan lot & fraksi; log append-only tanpa duplikat;
      validasi input; Python palsu (pola `PYTHON_BINARY=php`); tidak ada kata "peluang menang"/vonis.
- [x] Test Python untuk `plan_data.py`.
- [x] `php artisan test` penuh hijau, `vendor/bin/pint` pada file baru, `npm run build`.
- [x] Dicek di browser (form → hasil → riwayat).
- [x] Dicatat di `plan.md`, log §11 TM1, memori; commit & push.

## 8. Pelaksanaan (3 Des 2026)
- Halaman `/rencana-trade` (menu "Rencana Trade"). Kode: `RencanaTradeController`, `app/Services/RencanaTrade/`,
  `config/rencana_trade.php`, `quant/research_tm1/plan_data.py`, view `rencana-trade/index.blade.php`.
- Tambahan atas §6: yang dicatat sebagai acuan skala adalah close hari **sebelum** tanggal data (`close_prev`),
  karena bar hari berjalan bisa masih berubah.
- Test: 8 PHPUnit + 1 test Python baru; `php artisan test` 738 lulus; `npm run build`; dicek di browser
  (contoh BUMI 151/140/166, 10 hari). Catatan uji coba dihapus dari log sesudahnya.
- Belum: evaluasi kejujuran jangka panjang (perlu rencana nyata terkumpul).
